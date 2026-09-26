<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Settings registration, sanitisation and every settings save handler.
 *
 * Extracted from class-yatoon-admin.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Admin_Settings {

    /**
     * Register settings
     */
    /**
     * Redirect back to our settings page after options.php save
     */
    public function redirect_after_settings_save() {
        // Hook wp_redirect as early as possible so we catch options.php's redirect
        if ( ! empty( $_POST['option_page'] ) && 'yatoon_settings' === sanitize_key( wp_unslash( $_POST['option_page'] ) ) ) {
            $tab = ! empty( $_POST['yatoon_return_tab'] ) ? sanitize_key( wp_unslash( $_POST['yatoon_return_tab'] ) ) : 'general';
            add_filter( 'wp_redirect', function ( $location ) use ( $tab ) {
                if ( strpos( $location, 'settings-updated' ) !== false || strpos( $location, 'options.php' ) !== false ) {
                    return admin_url( 'admin.php?page=yatoon-booking-system&tab=' . $tab . '&settings-updated=true' );
                }
                return $location;
            }, 1 );
        }
    }

    // -- Admin-post.php save handlers -----------------------------------------

    private function save_options( $keys, $nonce_action, $checkboxes = array() ) {
        check_admin_referer( $nonce_action );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) );
        }

        // Appearance controls may be saved from Brand & Colors or General.
        // Determine whether the submitted Custom-theme fields differ before
        // overwriting the live values.
        $custom_theme_changed = $this->request_changes_custom_theme();

        $protected_empty_keys = array(
            'yatoon_square_access_token',
			'yatoon_square_oauth_client_secret',
            'yatoon_vagaro_api_key',
            'yatoon_vagaro_client_secret',
            'yatoon_deposit_stripe_secret',
            'yatoon_stripe_webhook_secret',
            'yatoon_square_webhook_signature_key',
            'yatoon_twilio_auth_token',
            'yatoon_whatsapp_access_token',
            'yatoon_google_cal_client_secret',
            'yatoon_google_cal_refresh_token',
            'yatoon_paypal_client_secret',
            'yatoon_square_application_id',
        );

        foreach ( $keys as $key ) {
            if ( isset( $_POST[ $key ] ) ) {
                $raw = wp_unslash( $_POST[ $key ] );
                $val = ( substr( $key, -6 ) === '_color' || substr( $key, -7 ) === '_colour' )
                    ? sanitize_hex_color( $raw )
                    : $this->sanitize_setting( $raw );
                if ( 'yatoon_booking_color_scheme' === $key ) {
                    $val = in_array( $val, array( 'follow-system', 'light', 'dark' ), true ) ? $val : 'follow-system';
                }
                if ( in_array( $key, array( 'yatoon_admin_color_scheme', 'yatoon_staff_portal_color_scheme' ), true ) ) {
                    $val = in_array( $val, array( 'light', 'dark' ), true ) ? $val : 'light';
                }
                if ( 'yatoon_paypal_environment' === $key ) {
                    $val = in_array( sanitize_key( $val ), array( 'live', 'sandbox' ), true ) ? sanitize_key( $val ) : 'live';
                }
                if ( 'yatoon_deposit_gateway' === $key ) {
                    $val = in_array( sanitize_key( $val ), array( 'stripe', 'paypal', 'woocommerce' ), true ) ? sanitize_key( $val ) : 'stripe';
                }
                if ( 'yatoon_square_payment_mode' === $key ) {
                    $val = in_array( sanitize_key( $val ), array( 'deposit', 'full' ), true ) ? sanitize_key( $val ) : 'deposit';
                }
                if ( 'yatoon_square_country_code' === $key ) {
                    $country = strtoupper( sanitize_text_field( $val ) );
                    $val = preg_match( '/^[A-Z]{2}$/', $country ) ? $country : 'US';
                }
                if ( 'yatoon_staff_pin_length' === $key ) {
                    $val = in_array( (int) $val, array( 4, 6 ), true ) ? (string) (int) $val : '6';
                }
                if ( 'yatoon_staff_idle_lock_minutes' === $key ) {
                    $val = in_array( (int) $val, array( 0, 2, 5, 10, 30 ), true ) ? (string) (int) $val : '5';
                }
                if ( $val === '' && in_array( $key, $protected_empty_keys, true ) ) {
                    continue;
                }
                if ( YATOON_Crypto::is_sensitive( $key ) ) {
                    YATOON_Crypto::update_option( $key, $val );
                } else {
                    update_option( $key, $val );
                }
            } elseif ( in_array( $key, $checkboxes, true ) ) {
                update_option( $key, '0' );
            }
        }

        if ( $custom_theme_changed ) {
            update_option( 'yatoon_booking_template', 'custom', false );
            update_option( 'yatoon_custom_theme_pending_save', '1', false );
            // The saved snapshot is now stale. Let the merchant explicitly
            // choose whether this revision updates it or becomes a new theme.
            delete_option( 'yatoon_active_custom_theme_id' );
            yatoon_purge_frontend_caches();
        } elseif ( isset( $_POST['yatoon_booking_template'] ) && 'custom' !== sanitize_key( wp_unslash( $_POST['yatoon_booking_template'] ) ) ) {
            delete_option( 'yatoon_custom_theme_pending_save' );
            delete_option( 'yatoon_active_custom_theme_id' );
        }

        $tab = isset( $_POST['yatoon_return_tab'] ) ? sanitize_key( wp_unslash( $_POST['yatoon_return_tab'] ) ) : 'general';
        wp_safe_redirect( add_query_arg( array(
            'page' => 'yatoon-booking-system',
            'tab'  => $tab,
            'saved' => '1',
        ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Settings that describe a reusable customer-facing Custom theme. Business
     * identity and integration settings deliberately stay out of a theme.
     *
     * @return array<int, string>
     */
    private function custom_theme_fields() {
        return array(
            'yatoon_primary_color', 'yatoon_secondary_color', 'yatoon_text_color', 'yatoon_body_text_color',
            'yatoon_accent_color', 'yatoon_price_color', 'yatoon_plugin_page_bg_color',
            'yatoon_plugin_card_bg_color', 'yatoon_plugin_border_color',
            'yatoon_banner_bg_color', 'yatoon_banner_text_color', 'yatoon_banner_btn_color',
            'yatoon_textus_bg_color', 'yatoon_textus_text_color',
            'yatoon_primary_button_bg_color', 'yatoon_primary_button_text_color',
            'yatoon_primary_button_font_size', 'yatoon_primary_button_radius',
            'yatoon_button_radius', 'yatoon_card_radius', 'yatoon_font_family',
            'sbs_button_radius', 'sbs_card_radius', 'sbs_font_family', 'sbs_readmore_color',
            'sbs_heading_font', 'sbs_heading_color', 'sbs_heading_size', 'sbs_main_title_size',
            'yatoon_cat_tab_size', 'sbs_cat_tab_size',
            'yatoon_add_btn_label', 'yatoon_add_btn_font', 'yatoon_add_btn_size',
            'yatoon_add_btn_text_color', 'yatoon_add_btn_bg_color', 'yatoon_add_btn_radius',
            'yatoon_back_btn_label', 'yatoon_back_btn_font', 'yatoon_back_btn_size',
            'yatoon_back_btn_text_color', 'yatoon_back_btn_bg_color', 'yatoon_back_btn_radius',
            'sbs_continue_btn_label', 'sbs_continue_btn_font', 'sbs_continue_btn_size',
            'sbs_continue_btn_text_color', 'sbs_continue_btn_bg_color', 'sbs_continue_btn_radius',
            'sbs_addmore_btn_label', 'sbs_addmore_btn_font', 'sbs_addmore_btn_size',
            'sbs_addmore_btn_text_color', 'sbs_addmore_btn_bg_color', 'sbs_addmore_btn_radius',
            'sbs_addmore2_btn_label', 'sbs_addmore2_btn_font', 'sbs_addmore2_btn_size',
            'sbs_addmore2_btn_text_color', 'sbs_addmore2_btn_bg_color', 'sbs_addmore2_btn_radius',
            'sbs_addmore3_btn_label', 'sbs_addmore3_btn_font', 'sbs_addmore3_btn_size',
            'sbs_addmore3_btn_text_color', 'sbs_addmore3_btn_bg_color', 'sbs_addmore3_btn_radius',
            'sbs_add_for_person_btn_label', 'sbs_add_for_person_btn_size',
            'sbs_add_for_person_btn_text_color', 'sbs_add_for_person_btn_bg_color', 'sbs_add_for_person_btn_radius',
            'sbs_add_guest_btn_label', 'sbs_add_guest_btn_size',
            'sbs_add_guest_btn_text_color', 'sbs_add_guest_btn_bg_color', 'sbs_add_guest_btn_radius',
            'sbs_confirm_btn_label', 'sbs_confirm_btn_font', 'sbs_confirm_btn_size',
            'sbs_confirm_btn_text_color', 'sbs_confirm_btn_bg_color', 'sbs_confirm_btn_radius',
            'sbs_confirm_single_btn_label', 'sbs_confirm_single_btn_size',
            'sbs_confirm_single_btn_text_color', 'sbs_confirm_single_btn_bg_color', 'sbs_confirm_single_btn_radius',
        );
    }

    private function custom_theme_limit() {
        return ybs_is_pro() ? 5 : 1;
    }

    private function custom_theme_value( $key, $value ) {
        $value = is_scalar( $value ) ? (string) $value : '';
        if ( substr( $key, -6 ) === '_color' || substr( $key, -7 ) === '_colour' ) {
            return sanitize_hex_color( $value );
        }
        if ( preg_match( '/(?:_size|_radius)$/', $key ) ) {
            return max( 0, min( 100, absint( $value ) ) );
        }
        return sanitize_text_field( $value );
    }

    private function custom_theme_snapshot() {
        $settings = array();
        foreach ( $this->custom_theme_fields() as $key ) {
            $value = get_option( $key, null );
            if ( null !== $value ) {
                $settings[ $key ] = $this->custom_theme_value( $key, $value );
            }
        }
        return $settings;
    }

    /**
     * Build a theme snapshot from the controls currently shown on the Brand
     * page. Missing controls retain their saved values so older admin pages and
     * programmatic callers remain compatible.
     *
     * @return array<string, mixed>
     */
    private function custom_theme_snapshot_from_request() {
        $settings        = $this->custom_theme_snapshot();
        $posted_settings = array();

        // Send the live Brand form as JSON. This avoids depending on nested
        // request-variable parsing and guarantees that Theme A and Theme B
        // receive the exact controls that were visible when each was saved.
        if ( isset( $_POST['settings_json'] ) && is_string( $_POST['settings_json'] ) ) {
            $decoded = json_decode( wp_unslash( $_POST['settings_json'] ), true );
            if ( is_array( $decoded ) ) {
                $posted_settings = $decoded;
            }
        } elseif ( isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ) {
            $posted_settings = wp_unslash( $_POST['settings'] );
        }

        foreach ( $this->custom_theme_fields() as $key ) {
            if ( array_key_exists( $key, $posted_settings ) ) {
                $settings[ $key ] = $this->custom_theme_value( $key, $posted_settings[ $key ] );
            }
        }

        return $settings;
    }

    private function custom_theme_library() {
        $stored = get_option( 'yatoon_custom_themes', array() );
        if ( ! is_array( $stored ) ) {
            return array();
        }

        $themes = array();
        foreach ( $stored as $theme ) {
            if ( ! is_array( $theme ) || empty( $theme['id'] ) || ! isset( $theme['settings'] ) || ! is_array( $theme['settings'] ) ) {
                continue;
            }
            $settings = array();
            foreach ( $this->custom_theme_fields() as $key ) {
                if ( array_key_exists( $key, $theme['settings'] ) ) {
                    $settings[ $key ] = $this->custom_theme_value( $key, $theme['settings'][ $key ] );
                }
            }
            $themes[] = array(
                'id'       => sanitize_key( $theme['id'] ),
                'name'     => sanitize_text_field( $theme['name'] ?? __( 'Custom theme', 'yatoon-booking-system' ) ),
                'settings' => $settings,
            );
        }
        return array_slice( $themes, 0, $this->custom_theme_limit() );
    }

    private function update_custom_theme_library( $themes ) {
        update_option( 'yatoon_custom_themes', array_values( $themes ), false );
    }

    private function request_changes_custom_theme() {
        foreach ( $this->custom_theme_fields() as $key ) {
            if ( ! array_key_exists( $key, $_POST ) ) {
                continue;
            }
            $posted = $this->custom_theme_value( $key, wp_unslash( $_POST[ $key ] ) );
            // An absent row means WordPress is using this field's displayed
            // default. Treat that as unchanged rather than turning a plain
            // Brand save into Custom on a fresh install.
            $current = get_option( $key, $posted );
            if ( $posted !== $this->custom_theme_value( $key, $current ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Keep Brand & Colors (which posts through options.php) in the same Custom
     * theme lifecycle as the Settings screen's admin-post save path.
     *
     * @param string $option    Updated option name.
     * @param mixed  $old_value Previous option value.
     * @param mixed  $value     New option value.
     * @return void
     */
    public function mark_custom_theme_from_brand_option_update( $option, $old_value, $value ) {
        if ( ! in_array( $option, $this->custom_theme_fields(), true ) ) {
            return;
        }

        if ( $this->custom_theme_value( $option, $old_value ) === $this->custom_theme_value( $option, $value ) ) {
            return;
        }

        update_option( 'yatoon_booking_template', 'custom', false );
        update_option( 'yatoon_custom_theme_pending_save', '1', false );
        delete_option( 'yatoon_active_custom_theme_id' );
        if ( function_exists( 'yatoon_purge_frontend_caches' ) ) {
            yatoon_purge_frontend_caches();
        }
    }

    public function ajax_save_custom_theme() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }

        $themes   = $this->custom_theme_library();
        $theme_id = isset( $_POST['theme_id'] ) ? sanitize_key( wp_unslash( $_POST['theme_id'] ) ) : '';
        $name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $name     = $name !== '' ? $name : __( 'Custom theme', 'yatoon-booking-system' );
        $snapshot = $this->custom_theme_snapshot_from_request();
        $saved    = false;

        foreach ( $themes as $index => $theme ) {
            if ( $theme_id !== '' && hash_equals( $theme['id'], $theme_id ) ) {
                $themes[ $index ]['name']     = $name;
                $themes[ $index ]['settings'] = $snapshot;
                $saved = true;
                break;
            }
        }

        if ( ! $saved ) {
            if ( count( $themes ) >= $this->custom_theme_limit() ) {
                wp_send_json_error( array( 'message' => sprintf( __( 'Your plan can save up to %d custom theme(s). Update an existing theme or delete one first.', 'yatoon-booking-system' ), $this->custom_theme_limit() ) ) );
            }
            $theme_id = 'theme-' . wp_generate_uuid4();
            $themes[] = array(
                'id'       => $theme_id,
                'name'     => $name,
                'settings' => $snapshot,
            );
        }

        $this->update_custom_theme_library( $themes );
        foreach ( $snapshot as $key => $value ) {
            update_option( $key, $value, false );
        }
        update_option( 'yatoon_active_custom_theme_id', $theme_id, false );
        update_option( 'yatoon_booking_template', 'custom', false );
        delete_option( 'yatoon_custom_theme_pending_save' );
        yatoon_purge_frontend_caches();
        wp_send_json_success( array(
            'message'         => __( 'Custom theme saved.', 'yatoon-booking-system' ),
            'themes'          => $themes,
            'active_theme_id' => $theme_id,
        ) );
    }

    public function ajax_apply_custom_theme() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }
        $theme_id = isset( $_POST['theme_id'] ) ? sanitize_key( wp_unslash( $_POST['theme_id'] ) ) : '';
        foreach ( $this->custom_theme_library() as $theme ) {
            if ( ! hash_equals( $theme['id'], $theme_id ) ) {
                continue;
            }
            foreach ( $theme['settings'] as $key => $value ) {
                update_option( $key, $value, false );
            }
            update_option( 'yatoon_active_custom_theme_id', $theme_id, false );
            update_option( 'yatoon_booking_template', 'custom', false );
            delete_option( 'yatoon_custom_theme_pending_save' );
            yatoon_purge_frontend_caches();
            wp_send_json_success(
                array(
                    'message' => __( 'Custom theme applied.', 'yatoon-booking-system' ),
                    'theme'   => $theme,
                )
            );
        }
        wp_send_json_error( array( 'message' => __( 'Custom theme not found.', 'yatoon-booking-system' ) ) );
    }

    public function ajax_rename_custom_theme() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }
        $theme_id = isset( $_POST['theme_id'] ) ? sanitize_key( wp_unslash( $_POST['theme_id'] ) ) : '';
        $name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        if ( $name === '' ) {
            wp_send_json_error( array( 'message' => __( 'Enter a theme name.', 'yatoon-booking-system' ) ) );
        }
        $themes = $this->custom_theme_library();
        foreach ( $themes as $index => $theme ) {
            if ( hash_equals( $theme['id'], $theme_id ) ) {
                $themes[ $index ]['name'] = $name;
                $this->update_custom_theme_library( $themes );
                wp_send_json_success( array(
                    'message'         => __( 'Custom theme renamed.', 'yatoon-booking-system' ),
                    'themes'          => $themes,
                    'active_theme_id' => get_option( 'yatoon_active_custom_theme_id', '' ),
                ) );
            }
        }
        wp_send_json_error( array( 'message' => __( 'Custom theme not found.', 'yatoon-booking-system' ) ) );
    }

    public function ajax_delete_custom_theme() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }
        $theme_id = isset( $_POST['theme_id'] ) ? sanitize_key( wp_unslash( $_POST['theme_id'] ) ) : '';
        $themes = array_values( array_filter( $this->custom_theme_library(), function( $theme ) use ( $theme_id ) {
            return ! hash_equals( $theme['id'], $theme_id );
        } ) );
        $this->update_custom_theme_library( $themes );
        if ( get_option( 'yatoon_active_custom_theme_id', '' ) === $theme_id ) {
            delete_option( 'yatoon_active_custom_theme_id' );
        }
        wp_send_json_success( array(
            'message'         => __( 'Custom theme deleted.', 'yatoon-booking-system' ),
            'themes'          => $themes,
            'active_theme_id' => get_option( 'yatoon_active_custom_theme_id', '' ),
        ) );
    }

    public function handle_save_general() {
        $this->save_options( array(
            'yatoon_active_platform', 'yatoon_booking_template', 'yatoon_booking_color_scheme', 'yatoon_admin_color_scheme', 'yatoon_staff_portal_color_scheme', 'yatoon_booking_snowfall_enabled', 'yatoon_booking_bats_enabled', 'yatoon_booking_pumpkins_enabled', 'yatoon_booking_emerald_effect_enabled', 'yatoon_square_environment', 'sbs_square_environment',
            'yatoon_square_access_token', 'yatoon_square_location_id', 'yatoon_square_oauth_client_id', 'yatoon_square_oauth_sandbox_client_id', 'yatoon_square_oauth_client_secret',
            'yatoon_vagaro_api_key', 'yatoon_vagaro_client_secret', 'yatoon_vagaro_region', 'yatoon_vagaro_business_id', 'yatoon_vagaro_timezone',
            'yatoon_auto_sync_enabled', 'yatoon_sync_interval',
            'yatoon_booking_sync_enabled', 'yatoon_booking_sync_interval',
			'yatoon_external_sync_fallback_local',
            'yatoon_square_webhook_signature_key',
            'yatoon_staff_idle_lock_minutes',
            'yatoon_staff_pin_length',
            'yatoon_phone_mode', 'yatoon_phone_required', 'yatoon_phone_preset_country',
            'yatoon_load_external_phone_assets', 'yatoon_use_ip_geo_phone_detect',
            'yatoon_verify_email_otp', 'yatoon_verify_sms_otp', 'yatoon_otp_expiry_minutes',
            'yatoon_policy_enabled', 'yatoon_policy_require_ack',
            'yatoon_policy_title', 'yatoon_policy_text', 'yatoon_policy_ack_label',
            'yatoon_consent_enabled', 'yatoon_consent_title', 'yatoon_consent_text',
            'yatoon_consent_signature_label',
            'yatoon_waitlist_enabled', 'yatoon_waitlist_auto_notify', 'yatoon_waitlist_claim_minutes',
            'yatoon_multi_appointment', 'yatoon_max_guests_together',
            'yatoon_multi_location_enabled', 'yatoon_booking_immersive_mode',
            'yatoon_show_next_opening', 'yatoon_show_availability_source_note',
            'yatoon_allow_design_upload',
            'yatoon_availability_help_text', 'yatoon_latest_end_hour',
            'yatoon_show_success_next', 'yatoon_success_next_title',
            'yatoon_success_action_note', 'yatoon_success_followup_text',
            'yatoon_success_deposit_text', 'yatoon_success_pay_later_text',
            'yatoon_rebooking_nudge_text', 'yatoon_rebooking_nudge_btn',
            'yatoon_show_venue_hero', 'yatoon_venue_kicker',
            'yatoon_venue_deposit_label', 'yatoon_venue_pay_later_label',
            'yatoon_tip_enabled', 'yatoon_tip_label', 'yatoon_tip_presets',
            'yatoon_gift_card_enabled', 'yatoon_enable_coupons',
            'yatoon_show_portal_banner', 'yatoon_portal_banner_bg',
            'yatoon_portal_banner_text', 'yatoon_portal_banner_prompt',
            'yatoon_portal_url', 'yatoon_portal_label', 'yatoon_portal_new_tab',
            'yatoon_portal_login_title', 'yatoon_portal_login_subtitle',
            'yatoon_portal_login_brand', 'yatoon_portal_btn_label',
            'yatoon_portal_primary_color', 'yatoon_book_new_url',
            'yatoon_portal_signin_label', 'yatoon_portal_signin_bg',
            'yatoon_portal_signin_text', 'yatoon_portal_signin_panel_bg',
            'yatoon_portal_email_signin_label', 'yatoon_portal_sms_signin_label',
            'yatoon_portal_email_login_enabled', 'yatoon_portal_sms_login_enabled',
            'yatoon_portal_change_service_enabled',
            'yatoon_show_ratings_on_cards', 'yatoon_public_rating_label',
            // 4.4.3: tax / VAT and invoicing.
            'yatoon_tax_enabled', 'yatoon_tax_rate', 'yatoon_tax_label',
            'yatoon_tax_prices_include', 'yatoon_tax_registration_id',
            'yatoon_invoice_enabled', 'yatoon_invoice_prefix',
            'yatoon_currency',
            'yatoon_deposit_enabled', 'yatoon_deposit_amount', 'yatoon_deposit_type',
            'yatoon_deposit_gateway', 'yatoon_paypal_environment',
            'yatoon_paypal_client_id', 'yatoon_paypal_client_secret',
            'yatoon_deposit_stripe_key', 'yatoon_deposit_stripe_secret',
            'yatoon_stripe_webhook_secret', 'yatoon_payment_request_url',
            'yatoon_square_application_id', 'yatoon_square_payment_mode',
            'yatoon_square_country_code',
            'yatoon_square_checkout_url', 'yatoon_square_app_url',
            'yatoon_square_checkout_note',
            'yatoon_whatsapp_enabled', 'yatoon_whatsapp_number',
            'yatoon_whatsapp_prefill', 'yatoon_whatsapp_label', 'yatoon_text_us_enabled',
            'yatoon_ai_service_helper_enabled', 'yatoon_ai_reply_drafts_enabled', 'yatoon_ai_reschedule_assistant_enabled',
            'yatoon_textus_bg_color', 'yatoon_textus_text_color',
            'yatoon_pwa_enabled', 'yatoon_contact_phone', 'yatoon_contact_email',
            'yatoon_business_address', 'yatoon_show_advanced_menu', 'yatoon_test_booking_mode',
            'yatoon_banner_bg_color',
            'yatoon_banner_btn_color', 'yatoon_banner_text_color',
        ), 'yatoon_save_general_settings', array(
            'yatoon_auto_sync_enabled', 'yatoon_booking_sync_enabled', 'yatoon_external_sync_fallback_local', 'yatoon_booking_snowfall_enabled', 'yatoon_booking_bats_enabled', 'yatoon_booking_pumpkins_enabled', 'yatoon_booking_emerald_effect_enabled',
            'yatoon_phone_required', 'yatoon_verify_email_otp', 'yatoon_verify_sms_otp',
            'yatoon_load_external_phone_assets', 'yatoon_use_ip_geo_phone_detect',
            'yatoon_policy_enabled', 'yatoon_policy_require_ack', 'yatoon_consent_enabled',
            'yatoon_waitlist_enabled', 'yatoon_waitlist_auto_notify', 'yatoon_waitlist_claim_minutes',
            'yatoon_multi_appointment', 'yatoon_multi_location_enabled',
            'yatoon_booking_immersive_mode', 'yatoon_show_next_opening',
            'yatoon_allow_design_upload',
            'yatoon_show_availability_source_note', 'yatoon_show_success_next',
            'yatoon_show_venue_hero', 'yatoon_tip_enabled', 'yatoon_gift_card_enabled',
            'yatoon_enable_coupons', 'yatoon_show_portal_banner', 'yatoon_portal_new_tab',
            'yatoon_portal_email_login_enabled', 'yatoon_portal_sms_login_enabled',
            'yatoon_portal_change_service_enabled',
            'yatoon_show_ratings_on_cards', 'yatoon_deposit_enabled',
            'yatoon_whatsapp_enabled', 'yatoon_text_us_enabled', 'yatoon_ai_service_helper_enabled',
            'yatoon_ai_reply_drafts_enabled', 'yatoon_ai_reschedule_assistant_enabled', 'yatoon_pwa_enabled', 'yatoon_push_relay_enabled',
            'yatoon_cof_enabled', 'yatoon_cof_require', 'yatoon_cof_auto_charge', 'yatoon_cof_noshow_mode',
            'yatoon_cof_noshow_amount', 'yatoon_cof_late_cancel_mode', 'yatoon_cof_late_cancel_amount',
            'yatoon_cof_late_cancel_hours', 'yatoon_cof_policy_text',
            'yatoon_show_advanced_menu', 'yatoon_test_booking_mode',
            // 4.4.3
            'yatoon_tax_enabled', 'yatoon_tax_prices_include', 'yatoon_invoice_enabled',
        ) );
        if ( class_exists( 'YATOON_Cron' ) ) { YATOON_Cron::maybe_reschedule_booking_sync();
        }
    }

    public function handle_save_ai_settings() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_save_ai_settings' );

        update_option( 'yatoon_ai_service_helper_enabled', ! empty( $_POST['yatoon_ai_service_helper_enabled'] ) ? '1' : '0' );
        update_option( 'yatoon_ai_reply_drafts_enabled', ! empty( $_POST['yatoon_ai_reply_drafts_enabled'] ) ? '1' : '0' );
        update_option( 'yatoon_ai_reschedule_assistant_enabled', ! empty( $_POST['yatoon_ai_reschedule_assistant_enabled'] ) ? '1' : '0' );

        // Capture the old display state before changing any of its options so
        // the redirect notice also detects the main switch and Text Us toggle.
        $previous_scope_signature = wp_json_encode( array(
            (string) get_option( 'yatoon_concierge_enabled', '0' ),
            (string) get_option( 'yatoon_concierge_display_scope', 'sitewide' ),
            (array) get_option( 'yatoon_concierge_display_pages', array() ),
            (string) get_option( 'yatoon_concierge_replace_textus', '1' ),
        ) );

        // Chat concierge. These live on this page rather than in General
        // Settings because every other AI switch is here, and this is the page
        // an owner opens when they go looking for one.
        update_option( 'yatoon_concierge_enabled', ! empty( $_POST['yatoon_concierge_enabled'] ) ? '1' : '0' );
        update_option( 'yatoon_concierge_manage_enabled', ! empty( $_POST['yatoon_concierge_manage_enabled'] ) ? '1' : '0' );
        update_option( 'yatoon_concierge_waitlist_enabled', ! empty( $_POST['yatoon_concierge_waitlist_enabled'] ) ? '1' : '0' );
        update_option( 'yatoon_concierge_replace_textus', ! empty( $_POST['yatoon_concierge_replace_textus'] ) ? '1' : '0' );
        update_option( 'yatoon_concierge_site_knowledge', ! empty( $_POST['yatoon_concierge_site_knowledge'] ) ? '1' : '0' );

        $concierge_display_scope = isset( $_POST['yatoon_concierge_display_scope'] )
            ? sanitize_key( wp_unslash( $_POST['yatoon_concierge_display_scope'] ) )
            : 'sitewide';
        update_option( 'yatoon_concierge_display_scope', in_array( $concierge_display_scope, array( 'sitewide', 'pages' ), true ) ? $concierge_display_scope : 'sitewide' );

        $concierge_display_pages = array();
        if ( isset( $_POST['yatoon_concierge_display_pages'] ) && is_array( $_POST['yatoon_concierge_display_pages'] ) ) {
            $requested_page_ids = array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['yatoon_concierge_display_pages'] ) ) ) ) );
            if ( ! empty( $requested_page_ids ) ) {
                $published_pages = get_posts( array(
                    'post_type'      => 'page',
                    'post_status'    => 'publish',
                    'post__in'       => $requested_page_ids,
                    'posts_per_page' => -1,
                    'fields'         => 'ids',
                    'orderby'        => 'post__in',
                ) );
                $concierge_display_pages = array_map( 'absint', $published_pages );
            }
        }
        update_option( 'yatoon_concierge_display_pages', $concierge_display_pages );
        update_option( 'yatoon_concierge_exclude_staff_portal', ! empty( $_POST['yatoon_concierge_exclude_staff_portal'] ) ? '1' : '0' );
        update_option( 'yatoon_concierge_title', isset( $_POST['yatoon_concierge_title'] ) ? sanitize_text_field( wp_unslash( $_POST['yatoon_concierge_title'] ) ) : '' );
        update_option( 'yatoon_concierge_greeting', isset( $_POST['yatoon_concierge_greeting'] ) ? sanitize_textarea_field( wp_unslash( $_POST['yatoon_concierge_greeting'] ) ) : '' );
        update_option( 'yatoon_concierge_facts', isset( $_POST['yatoon_concierge_facts'] ) ? sanitize_textarea_field( wp_unslash( $_POST['yatoon_concierge_facts'] ) ) : '' );
        $concierge_accent = isset( $_POST['yatoon_concierge_accent_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['yatoon_concierge_accent_color'] ) ) : '';
        update_option( 'yatoon_concierge_accent_color', $concierge_accent ? $concierge_accent : '#111827' );
        // The chat renders from a cached catalogue snapshot; drop it so a
        // settings change is visible on the next page load rather than in five
        // minutes.
        // The cache key is scoped per audience and locale, so deleting a fixed
        // key here would miss every live entry. Let the feature retire its own.
        if ( method_exists( 'YATOON_AI_Concierge', 'purge_catalog_cache' ) ) {
            YATOON_AI_Concierge::purge_catalog_cache();
        } else {
            delete_transient( 'yatoon_concierge_catalog' );
            delete_transient( 'yatoon_concierge_catalog_v2' );
        }
        // The widget lives in wp_footer, so clearing only its catalogue cache
        // leaves stale full-page HTML visible after a scope change.
        if ( function_exists( 'yatoon_purge_frontend_caches' ) ) {
            yatoon_purge_frontend_caches();
        }
        $frontend_title = isset( $_POST['yatoon_ai_frontend_title'] ) ? sanitize_text_field( wp_unslash( $_POST['yatoon_ai_frontend_title'] ) ) : '';
        update_option( 'yatoon_ai_frontend_title', $frontend_title !== '' ? $frontend_title : __( 'Not sure what to book?', 'yatoon-booking-system' ) );
        $privacy_note = isset( $_POST['yatoon_ai_privacy_note'] ) ? sanitize_text_field( wp_unslash( $_POST['yatoon_ai_privacy_note'] ) ) : '';
        update_option( 'yatoon_ai_privacy_note', $privacy_note !== '' ? $privacy_note : __( 'Please do not include medical, payment, or other sensitive information.', 'yatoon-booking-system' ) );
        $frontend_font_size = isset( $_POST['yatoon_ai_frontend_font_size'] ) ? absint( wp_unslash( $_POST['yatoon_ai_frontend_font_size'] ) ) : 14;
        update_option( 'yatoon_ai_frontend_font_size', (string) min( 24, max( 11, $frontend_font_size ) ) );
        $frontend_text_color = isset( $_POST['yatoon_ai_frontend_text_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['yatoon_ai_frontend_text_color'] ) ) : '#111827';
        update_option( 'yatoon_ai_frontend_text_color', $frontend_text_color ?: '#111827' );
        $frontend_bg_color = isset( $_POST['yatoon_ai_frontend_bg_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['yatoon_ai_frontend_bg_color'] ) ) : '#f8fafc';
        update_option( 'yatoon_ai_frontend_bg_color', $frontend_bg_color ?: '#f8fafc' );
        $display_mode = isset( $_POST['yatoon_ai_display_mode'] ) ? sanitize_key( wp_unslash( $_POST['yatoon_ai_display_mode'] ) ) : 'collapsed';
        update_option( 'yatoon_ai_display_mode', in_array( $display_mode, array( 'expanded', 'collapsed' ), true ) ? $display_mode : 'collapsed' );
        $frontend_profile = isset( $_POST['yatoon_ai_frontend_profile'] ) ? sanitize_key( wp_unslash( $_POST['yatoon_ai_frontend_profile'] ) ) : 'fast';
        update_option( 'yatoon_ai_frontend_profile', in_array( $frontend_profile, array( 'fast', 'balanced', 'quality' ), true ) ? $frontend_profile : 'fast' );
        $cache_minutes = isset( $_POST['yatoon_ai_cache_minutes'] ) ? absint( wp_unslash( $_POST['yatoon_ai_cache_minutes'] ) ) : 30;
        update_option( 'yatoon_ai_cache_minutes', min( 120, max( 5, $cache_minutes ) ) );
        $hourly_cap = isset( $_POST['yatoon_ai_provider_hourly_cap'] ) ? absint( wp_unslash( $_POST['yatoon_ai_provider_hourly_cap'] ) ) : 60;
        update_option( 'yatoon_ai_provider_hourly_cap', min( 10000, max( 60, $hourly_cap ) ) );

        $allowed_providers = array( 'google', 'openai', 'anthropic' );
        $provider_order = array();
        if ( isset( $_POST['yatoon_ai_provider_order'] ) && is_array( $_POST['yatoon_ai_provider_order'] ) ) {
            foreach ( wp_unslash( $_POST['yatoon_ai_provider_order'] ) as $provider ) {
                $provider = sanitize_key( wp_unslash( $provider ) );
                if ( in_array( $provider, $allowed_providers, true ) && ! in_array( $provider, $provider_order, true ) ) {
                    $provider_order[] = $provider;
                }
            }
        }
        foreach ( $allowed_providers as $provider ) {
            if ( ! in_array( $provider, $provider_order, true ) ) {
                $provider_order[] = $provider;
            }
        }
        update_option( 'yatoon_ai_provider_order', $provider_order );

        $allowed_models = array(
            'google'    => array( 'gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'gemini-3.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-flash-lite', 'gemini-2.0-flash', 'gemini-2.0-flash-lite', 'gemini-1.5-flash', 'gemini-1.5-flash-8b' ),
            'openai'    => array( 'gpt-6-luna', 'gpt-5.6-luna', 'gpt-5.6-terra', 'gpt-5.6-sol', 'gpt-5-mini', 'gpt-5-nano', 'gpt-4.1-mini', 'gpt-4.1-nano', 'gpt-4o-mini' ),
            'anthropic' => array( 'claude-haiku-4-5', 'claude-sonnet-5', 'claude-opus-5', 'claude-fable-5', 'claude-3-5-haiku-20241022', 'claude-3-haiku-20240307', 'claude-3-5-sonnet-20241022', 'claude-3-7-sonnet-20250219' ),
        );
        $model_defaults = array(
            'google'    => 'gemini-3.8-flash',
            'openai'    => 'gpt-6-luna',
            'anthropic' => 'claude-3-5-haiku-20241022',
        );
        foreach ( $allowed_models as $provider => $models ) {
            $posted = isset( $_POST[ 'yatoon_ai_model_' . $provider ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'yatoon_ai_model_' . $provider ] ) ) : $model_defaults[ $provider ];
            update_option( 'yatoon_ai_model_' . $provider, in_array( $posted, $models, true ) ? $posted : $model_defaults[ $provider ] );
        }

        $new_scope_signature = wp_json_encode( array(
            (string) get_option( 'yatoon_concierge_enabled', '0' ),
            (string) get_option( 'yatoon_concierge_display_scope', 'sitewide' ),
            (array) get_option( 'yatoon_concierge_display_pages', array() ),
            (string) get_option( 'yatoon_concierge_replace_textus', '1' ),
        ) );

        $redirect_args = array(
            'page'  => 'yatoon-ai-assistant',
            'saved' => '1',
        );
        if ( $previous_scope_signature !== $new_scope_signature ) {
            $redirect_args['scope_changed'] = '1';
        }

        wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
        exit;
    }

    public function handle_save_email() {
        $this->save_options( array(
            'yatoon_send_confirmation_email', 'yatoon_email_notify_admin',
            'yatoon_email_subject', 'yatoon_email_template', 'yatoon_email_template_style',
            'yatoon_manage_booking_page_id', 'yatoon_staff_portal_page_id', 'yatoon_manage_token_days',
            'yatoon_manage_min_hours_before', 'yatoon_manage_allow_reschedule',
            'yatoon_manage_notify_admin_cancel', 'yatoon_manage_notify_admin_reschedule',
            'yatoon_reminder_enabled', 'yatoon_reminder_hours_before',
            'yatoon_reminder_subject', 'yatoon_reminder_template',
            'yatoon_review_enabled', 'yatoon_review_hours_after',
            'yatoon_review_subject', 'yatoon_review_template', 'yatoon_review_google_link',
            'yatoon_cancel_subject', 'yatoon_cancel_template',
            'yatoon_reschedule_subject', 'yatoon_reschedule_template',
            'yatoon_no_show_followup_enabled', 'yatoon_no_show_followup_hours_after',
            'yatoon_no_show_followup_subject', 'yatoon_no_show_followup_template',
        ), 'yatoon_save_email_settings', array(
            'yatoon_send_confirmation_email', 'yatoon_email_notify_admin',
            'yatoon_reminder_enabled', 'yatoon_review_enabled',
            'yatoon_manage_allow_reschedule', 'yatoon_manage_notify_admin_cancel',
            'yatoon_manage_notify_admin_reschedule', 'yatoon_no_show_followup_enabled',
        ) );
    }

    public function handle_save_sms() {
        $this->save_options( array(
            'yatoon_twilio_enabled', 'yatoon_twilio_account_sid', 'yatoon_twilio_auth_token',
            'yatoon_twilio_from_number', 'yatoon_twilio_admin_number',
            'yatoon_twilio_customer_sms', 'yatoon_twilio_customer_template',
            'yatoon_twilio_admin_sms', 'yatoon_twilio_admin_template',
            'yatoon_twilio_reminder_sms', 'yatoon_twilio_reminder_template',
            'yatoon_twilio_logs',
            'yatoon_whatsapp_cloud_enabled', 'yatoon_whatsapp_phone_number_id',
            'yatoon_whatsapp_access_token', 'yatoon_whatsapp_api_version',
            'yatoon_whatsapp_language', 'yatoon_whatsapp_customer_confirmation',
            'yatoon_whatsapp_confirmation_template', 'yatoon_whatsapp_admin_alert',
            'yatoon_whatsapp_admin_number', 'yatoon_whatsapp_admin_template',
            'yatoon_whatsapp_reminder_enabled', 'yatoon_whatsapp_reminder_template',
            'yatoon_whatsapp_customer_updates', 'yatoon_whatsapp_cancel_template',
            'yatoon_whatsapp_reschedule_template', 'yatoon_whatsapp_test_template',
        ), 'yatoon_save_sms_settings', array(
            'yatoon_twilio_enabled', 'yatoon_twilio_customer_sms',
            'yatoon_twilio_admin_sms', 'yatoon_twilio_reminder_sms', 'yatoon_twilio_logs',
            'yatoon_whatsapp_cloud_enabled', 'yatoon_whatsapp_customer_confirmation',
            'yatoon_whatsapp_admin_alert', 'yatoon_whatsapp_reminder_enabled',
            'yatoon_whatsapp_customer_updates',
        ) );
    }

    public function handle_save_calendar() {
        $this->save_options( array(
            'yatoon_google_cal_enabled', 'yatoon_google_cal_calendar_id',
            'yatoon_google_cal_client_id', 'yatoon_google_cal_client_secret',
            'yatoon_google_cal_refresh_token', 'yatoon_google_cal_send_invites',
            // 4.4.3: two-way sync.
            'yatoon_google_cal_two_way', 'yatoon_google_cal_two_way_shared',
        ), 'yatoon_save_calendar_settings', array(
            'yatoon_google_cal_enabled', 'yatoon_google_cal_send_invites',
            'yatoon_google_cal_two_way', 'yatoon_google_cal_two_way_shared',
        ) );

        // Per-staff calendar IDs arrive as an array, which save_options() does
        // not handle, so store them separately.
        if ( isset( $_POST['yatoon_google_cal_staff_map'] ) && is_array( $_POST['yatoon_google_cal_staff_map'] ) ) {
            check_admin_referer( 'yatoon_save_calendar_settings' );
            if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
                return;
            }
            $map = array();
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value sanitized below.
            foreach ( wp_unslash( $_POST['yatoon_google_cal_staff_map'] ) as $staff_id => $calendar_id ) {
                $calendar_id = sanitize_text_field( (string) $calendar_id );
                if ( '' !== trim( $calendar_id ) ) {
                    $map[ absint( $staff_id ) ] = $calendar_id;
                }
            }
            update_option( 'yatoon_google_cal_staff_map', $map, false );
            if ( class_exists( 'YATOON_Google_Calendar' ) ) {
                YATOON_Google_Calendar::flush_busy_cache();
            }
        }
    }

    public function handle_save_integrations() {
        check_admin_referer( 'yatoon_save_integrations_settings' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) );
        }
        $checkboxes = array( 'yatoon_woocommerce_enabled', 'yatoon_woocommerce_email_payment_link', 'yatoon_webhooks_enabled', 'yatoon_zoom_enabled', 'yatoon_zoom_email_link', 'yatoon_google_meet_enabled', 'yatoon_google_meet_email_link' );
        foreach ( $checkboxes as $key ) { update_option( $key, isset( $_POST[ $key ] ) ? '1' : '0' );
        }
        $text = array( 'yatoon_zoom_account_id', 'yatoon_zoom_client_id', 'yatoon_zoom_host_user' );
        foreach ( $text as $key ) { update_option( $key, isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '' );
        }
        $gateway = isset( $_POST['yatoon_deposit_gateway'] ) ? sanitize_key( wp_unslash( $_POST['yatoon_deposit_gateway'] ) ) : 'stripe';
        update_option( 'yatoon_deposit_gateway', in_array( $gateway, array( 'stripe', 'paypal', 'woocommerce' ), true ) ? $gateway : 'stripe' );
        $hold_minutes = isset( $_POST['yatoon_woocommerce_hold_minutes'] ) ? absint( $_POST['yatoon_woocommerce_hold_minutes'] ) : 30;
        update_option( 'yatoon_woocommerce_hold_minutes', min( 120, max( 5, $hold_minutes ) ) );
        if ( isset( $_POST['yatoon_webhook_url'] ) ) {
            update_option( 'yatoon_webhook_url', esc_url_raw( wp_unslash( $_POST['yatoon_webhook_url'] ) ) );
        }
        foreach ( array( 'yatoon_webhook_secret', 'yatoon_zoom_client_secret' ) as $key ) {
            $value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
            if ( '' !== $value ) { YATOON_Crypto::update_option( $key, $value );
            }
        }
        $service_fields = array( 'yatoon_zoom_service_ids', 'yatoon_google_meet_service_ids' );
        foreach ( $service_fields as $field ) {
            $values = isset( $_POST[ $field ] ) ? (array) wp_unslash( $_POST[ $field ] ) : array();
            update_option( $field, array_values( array_unique( array_filter( array_map( 'absint', $values ) ) ) ), false );
        }
        $allowed_events = array( 'booking.created', 'booking.cancelled', 'booking.rescheduled', 'booking.no_show' );
        if ( isset( $_POST['yatoon_webhook_events'] ) ) {
            $events = (array) wp_unslash( $_POST['yatoon_webhook_events'] );
            $events = array_values( array_intersect( $allowed_events, array_map( 'sanitize_text_field', $events ) ) );
            update_option( 'yatoon_webhook_events', $events, false );
        }
        if ( ! class_exists( 'YATOON_Webhooks' ) && file_exists( SBS_PLUGIN_DIR . 'includes/pro/class-yatoon-webhooks.php' ) ) {
            require_once SBS_PLUGIN_DIR . 'includes/pro/class-yatoon-webhooks.php';
        }
        if ( class_exists( 'YATOON_Webhooks' ) ) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every nested value is sanitized by the endpoint registry.
            YATOON_Webhooks::save_admin_endpoints( wp_unslash( $_POST['yatoon_webhook_endpoints'] ?? array() ) );
            $saved_endpoints = YATOON_Webhooks::endpoints( true );
            if ( $saved_endpoints ) {
                $primary = reset( $saved_endpoints );
                update_option( 'yatoon_webhook_url', $primary['url'], false );
                update_option( 'yatoon_webhook_events', array_values( array_unique( array_merge( ...array_column( $saved_endpoints, 'events' ) ) ) ), false );
                update_option( 'yatoon_webhook_include_customer', ! empty( $primary['include_customer'] ) ? '1' : '0', false );
                YATOON_Crypto::update_option( 'yatoon_webhook_secret', (string) $primary['secret_plain'] );
            }
        }
        delete_transient( 'yatoon_zoom_access_token' );
        wp_safe_redirect( add_query_arg( array( 'page' => 'yatoon-booking-system', 'tab' => 'integrations', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public function handle_save_brand() {
        $this->save_options( array(
            'yatoon_business_name', 'yatoon_business_logo', 'yatoon_business_logo_id',
            'yatoon_primary_color', 'yatoon_secondary_color', 'yatoon_text_color', 'yatoon_body_text_color',
            'yatoon_accent_color', 'yatoon_price_color', 'yatoon_button_radius', 'yatoon_card_radius',
            'yatoon_plugin_page_bg_color', 'yatoon_plugin_card_bg_color', 'yatoon_plugin_border_color',
            'yatoon_primary_button_bg_color', 'yatoon_primary_button_text_color',
            'yatoon_primary_button_font_size', 'yatoon_primary_button_radius',
            'yatoon_font_family', 'sbs_button_radius', 'sbs_card_radius', 'sbs_font_family',
            'sbs_readmore_color', 'sbs_heading_font', 'sbs_heading_color',
            'sbs_heading_size', 'sbs_main_title_size',
            'yatoon_cat_tab_size', 'sbs_cat_tab_size',
            'yatoon_load_google_fonts',
            'yatoon_business_address', 'yatoon_business_phone', 'yatoon_business_website',
            'yatoon_contact_phone', 'yatoon_contact_email',
            // Button Labels, Fonts & Colours panel (10 buttons) - these were
            // registered via register_setting() but never actually added to
            // this whitelist, so every field below was silently discarded on
            // save regardless of what the merchant typed in - not a caching
            // issue, not a CSS cascade issue, the value never reached the
            // database in the first place.
            'yatoon_add_btn_label', 'yatoon_add_btn_font', 'yatoon_add_btn_size',
            'yatoon_add_btn_text_color', 'yatoon_add_btn_bg_color', 'yatoon_add_btn_radius',
            'yatoon_back_btn_label', 'yatoon_back_btn_font', 'yatoon_back_btn_size',
            'yatoon_back_btn_text_color', 'yatoon_back_btn_bg_color', 'yatoon_back_btn_radius',
            'sbs_continue_btn_label', 'sbs_continue_btn_font', 'sbs_continue_btn_size',
            'sbs_continue_btn_text_color', 'sbs_continue_btn_bg_color', 'sbs_continue_btn_radius',
            'sbs_addmore_btn_label', 'sbs_addmore_btn_font', 'sbs_addmore_btn_size',
            'sbs_addmore_btn_text_color', 'sbs_addmore_btn_bg_color', 'sbs_addmore_btn_radius',
            'sbs_addmore2_btn_label', 'sbs_addmore2_btn_font', 'sbs_addmore2_btn_size',
            'sbs_addmore2_btn_text_color', 'sbs_addmore2_btn_bg_color', 'sbs_addmore2_btn_radius',
            'sbs_addmore3_btn_label', 'sbs_addmore3_btn_font', 'sbs_addmore3_btn_size',
            'sbs_addmore3_btn_text_color', 'sbs_addmore3_btn_bg_color', 'sbs_addmore3_btn_radius',
            'sbs_add_for_person_btn_label', 'sbs_add_for_person_btn_size',
            'sbs_add_for_person_btn_text_color', 'sbs_add_for_person_btn_bg_color', 'sbs_add_for_person_btn_radius',
            'sbs_add_guest_btn_label', 'sbs_add_guest_btn_size',
            'sbs_add_guest_btn_text_color', 'sbs_add_guest_btn_bg_color', 'sbs_add_guest_btn_radius',
            'sbs_confirm_btn_label', 'sbs_confirm_btn_font', 'sbs_confirm_btn_size',
            'sbs_confirm_btn_text_color', 'sbs_confirm_btn_bg_color', 'sbs_confirm_btn_radius',
            'sbs_confirm_single_btn_label', 'sbs_confirm_single_btn_size',
            'sbs_confirm_single_btn_text_color', 'sbs_confirm_single_btn_bg_color', 'sbs_confirm_single_btn_radius',
        ), 'yatoon_save_brand_settings', array(
            'yatoon_load_google_fonts',
        ) );
    }

    public function sanitize_setting( $value ) {
        if (is_array($value)) {
            return array_map(array($this, 'sanitize_setting'), $value);
        }

        if (is_bool($value) || is_numeric($value)) {
            return $value;
        }

        return sanitize_textarea_field(wp_unslash($value));
    }

    public function sanitize_service_id_list( $value ) {
        if (!is_array($value)) {
            $value = explode(',', (string) $value);
        }

        $ids = array();
        foreach ($value as $id) {
            $id = absint($id);
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function register_settings() {
        register_setting('yatoon_settings', 'yatoon_square_access_token', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_square_location_id', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_square_environment', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_square_booking_widget_id', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_booking_template', array('sanitize_callback' => 'sanitize_key'));
        register_setting('yatoon_settings', 'yatoon_booking_snowfall_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_booking_bats_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_booking_pumpkins_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_booking_emerald_effect_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_show_advanced_menu', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_test_booking_mode', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_booking_sync_enabled',  array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_booking_sync_interval', array('sanitize_callback' => array($this, 'sanitize_setting')));
		register_setting('yatoon_settings', 'yatoon_external_sync_fallback_local', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_auto_sync_enabled', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_sync_interval', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_use_hybrid_mode', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_pwa_enabled', array('sanitize_callback' => array($this, 'sanitize_setting')));
        // 4.6.1: the push relay sends data to a Cloudflare Worker operated by
        // the plugin author. It stays off until the site owner opts in.
        register_setting('yatoon_settings', 'yatoon_push_relay_enabled', array('sanitize_callback' => array($this, 'sanitize_setting')));

        // 4.6.1 card on file + cancellation policy fees.
        foreach ( array(
            'yatoon_cof_enabled',
            'yatoon_cof_require',
            'yatoon_cof_auto_charge',
            'yatoon_cof_noshow_mode',
            'yatoon_cof_late_cancel_mode',
        ) as $yatoon_cof_key ) {
            register_setting( 'yatoon_settings', $yatoon_cof_key, array( 'sanitize_callback' => array( $this, 'sanitize_setting' ) ) );
        }
        register_setting( 'yatoon_settings', 'yatoon_cof_noshow_amount', array( 'sanitize_callback' => 'floatval' ) );
        register_setting( 'yatoon_settings', 'yatoon_cof_late_cancel_amount', array( 'sanitize_callback' => 'floatval' ) );
        register_setting( 'yatoon_settings', 'yatoon_cof_late_cancel_hours', array( 'sanitize_callback' => 'absint' ) );
        register_setting( 'yatoon_settings', 'yatoon_cof_policy_text', array( 'sanitize_callback' => 'sanitize_textarea_field' ) );
        register_setting('yatoon_settings', 'yatoon_send_confirmation_email', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_email_subject', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_email_template', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_contact_phone', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_business_phone', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_business_address', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_business_website', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_business_phone', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_business_address', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_business_website', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_book_new_url', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_url', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_category_order', array('type'=>'array','sanitize_callback'=>function ( $v ) {
return is_array($v)?array_map('intval',$v):array();
},));
        register_setting('yatoon_brand_settings', 'yatoon_category_order', array('sanitize_callback' => 'sanitize_textarea_field'));
        register_setting('yatoon_settings', 'yatoon_show_portal_banner', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_portal_banner_prompt', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_new_tab', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_primary_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_banner_bg', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_banner_text', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_login_title', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_login_brand', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_login_subtitle', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_signin_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_email_signin_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_sms_signin_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_portal_signin_bg', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_settings', 'yatoon_portal_signin_text', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_settings', 'yatoon_portal_signin_panel_bg', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_settings', 'yatoon_portal_email_login_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_portal_sms_login_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_portal_change_service_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_show_venue_hero', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_venue_kicker', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_public_rating_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_venue_pay_later_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_venue_deposit_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_contact_email', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_text_us_enabled', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_text_us_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_waitlist_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_show_availability_source_note', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_show_success_next', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_success_next_title', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_success_pay_later_text', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_success_deposit_text', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_success_followup_text', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_success_action_note', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_rebooking_nudge_text', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_rebooking_nudge_btn',  array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_rating_enabled',       array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_rating_hours_after',   array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_rating_auto_approve',  array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_rating_subject',       array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_tip_enabled',   array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_tip_presets',   array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_tip_label',     array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_whatsapp_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_whatsapp_number',  array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_whatsapp_label',   array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_whatsapp_prefill', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_availability_help_text', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_load_google_fonts', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_load_external_phone_assets', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_use_ip_geo_phone_detect', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_price_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_banner_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_banner_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_banner_btn_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_textus_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_textus_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_slot_interval', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'sbs_header_offset', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_max_guests_together', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_max_advance_days', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_booking_immersive_mode', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'sbs_business_hours', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_active_platform', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_vagaro_api_key', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_vagaro_client_secret', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_vagaro_region', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_vagaro_business_id', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_settings', 'yatoon_consent_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_consent_title', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_consent_text', array('sanitize_callback' => 'sanitize_textarea_field'));
        register_setting('yatoon_settings', 'yatoon_consent_signature_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_policy_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_policy_require_ack', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_policy_title', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_policy_text', array('sanitize_callback' => 'sanitize_textarea_field'));
        register_setting('yatoon_settings', 'yatoon_policy_ack_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_waitlist_auto_notify', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_waitlist_claim_minutes', array('sanitize_callback' => 'absint'));

        // Customer self-service (manage booking)
        register_setting('yatoon_settings', 'yatoon_manage_booking_page_id', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_staff_portal_page_id', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_manage_token_days',      array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_manage_min_hours_before',array('sanitize_callback' => 'absint'));
        register_setting('yatoon_settings', 'yatoon_manage_allow_reschedule',array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_manage_notify_admin_cancel',    array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_manage_notify_admin_reschedule',array('sanitize_callback' => 'sanitize_text_field'));

        // Staff Calendar settings
        register_setting('yatoon_settings', 'yatoon_calendar_hidden_staff',  array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_calendar_timezone',      array('sanitize_callback' => 'sanitize_text_field'));

        // Deposit settings
        register_setting('yatoon_settings', 'yatoon_deposit_enabled',        array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_deposit_type',           array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_deposit_amount',         array('sanitize_callback' => 'floatval'));
        register_setting('yatoon_settings', 'yatoon_deposit_stripe_key',     array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_deposit_stripe_secret',  array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_payment_request_url',    array('sanitize_callback' => 'esc_url_raw'));
        register_setting('yatoon_settings', 'yatoon_square_checkout_url',    array('sanitize_callback' => 'esc_url_raw'));
        register_setting('yatoon_settings', 'yatoon_square_app_url',         array('sanitize_callback' => 'esc_url_raw'));
        register_setting('yatoon_settings', 'yatoon_square_checkout_note',   array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_square_no_show_fee_enabled', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_square_no_show_fee_amount',  array('sanitize_callback' => 'floatval'));
        register_setting('yatoon_settings', 'yatoon_square_no_show_fee_note',    array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_stripe_webhook_secret',  array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_settings', 'yatoon_square_webhook_signature_key', array('sanitize_callback' => 'sanitize_text_field'));

        // Brand settings
        register_setting('yatoon_brand_settings', 'yatoon_business_name', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_business_logo', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_business_logo_id', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_primary_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_secondary_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_plugin_page_bg_color', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_brand_settings', 'yatoon_plugin_card_bg_color', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_brand_settings', 'yatoon_plugin_border_color', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_brand_settings', 'yatoon_primary_button_bg_color', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_brand_settings', 'yatoon_primary_button_text_color', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_brand_settings', 'yatoon_primary_button_font_size', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_brand_settings', 'yatoon_primary_button_radius', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_brand_settings', 'sbs_readmore_color', array('sanitize_callback' => 'sanitize_hex_color'));
        register_setting('yatoon_brand_settings', 'sbs_font_family', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_heading_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_heading_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_heading_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_main_title_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_cat_tab_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_cat_tab_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_show_popular_picks', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_brand_settings', 'yatoon_popular_picks_mobile_count', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_brand_settings', 'yatoon_popular_picks_desktop_count', array('sanitize_callback' => 'absint'));
        register_setting('yatoon_brand_settings', 'yatoon_popular_pick_service_ids', array('sanitize_callback' => array($this, 'sanitize_service_id_list')));
        register_setting('yatoon_brand_settings', 'yatoon_service_popular_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_customize_kicker', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_related_eyebrow', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_related_title', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_related_hint', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_main_group_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_main_group_help', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_addon_group_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_addon_group_help', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_recommended_badge_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_popular_badge_label', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('yatoon_brand_settings', 'yatoon_option_addon_badge_label', array('sanitize_callback' => 'sanitize_text_field'));
        // Button shared font
        register_setting('yatoon_brand_settings', 'sbs_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        // Per-button fonts
        register_setting('yatoon_brand_settings', 'yatoon_add_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_back_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_continue_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        // ADD / service button
        register_setting('yatoon_brand_settings', 'yatoon_add_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_add_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_add_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_add_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_add_btn_radius', array('sanitize_callback' => 'absint'));
        // Back button
        register_setting('yatoon_brand_settings', 'yatoon_back_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_back_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_back_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_back_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'yatoon_back_btn_radius', array('sanitize_callback' => 'absint'));
        // Continue button
        register_setting('yatoon_brand_settings', 'sbs_continue_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_continue_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_continue_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_continue_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_continue_btn_radius', array('sanitize_callback' => 'absint'));
        // Add More Services button
        register_setting('yatoon_brand_settings', 'yatoon_addmore_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore_btn_radius', array('sanitize_callback' => 'absint'));
        // Add More Services button (calendar page, step 4)
        register_setting('yatoon_brand_settings', 'sbs_addmore2_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore2_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore2_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore2_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore2_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore2_btn_radius', array('sanitize_callback' => 'absint'));
        // Add More Services button (green banner top of calendar, step 4)
        register_setting('yatoon_brand_settings', 'sbs_addmore3_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore3_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore3_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore3_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore3_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_addmore3_btn_radius', array('sanitize_callback' => 'absint'));

        register_setting('yatoon_brand_settings', 'sbs_add_for_person_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_for_person_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_for_person_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_for_person_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_for_person_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_for_person_btn_radius', array('sanitize_callback' => 'absint'));

        register_setting('yatoon_brand_settings', 'sbs_add_guest_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_guest_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_guest_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_guest_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_guest_btn_font', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_add_guest_btn_radius', array('sanitize_callback' => 'absint'));
        // Confirm / Submit button
        register_setting('yatoon_brand_settings', 'sbs_confirm_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_btn_radius', array('sanitize_callback' => 'absint'));
        // Confirm single (1 appointment)
        register_setting('yatoon_brand_settings', 'sbs_confirm_single_btn_label', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_single_btn_size', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_single_btn_text_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_single_btn_bg_color', array('sanitize_callback' => array($this, 'sanitize_setting')));
        register_setting('yatoon_brand_settings', 'sbs_confirm_single_btn_radius', array('sanitize_callback' => 'absint'));
    }

    /**
     * Handle Business Hours form save
     */
    public function handle_save_business_hours() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
        }
        check_admin_referer('yatoon_save_business_hours');

        $hours_raw = isset($_POST['hours']) ? $_POST['hours'] : array();
        YATOON_Business_Hours::save_hours($hours_raw);

        $interval = intval($_POST['sbs_slot_interval'] ?? 30);
        update_option('yatoon_slot_interval', in_array($interval, array(15,30,45,60)) ? $interval : 30);

        // Save multi-appointment mode toggle
        $multi_appt = isset($_POST['yatoon_multi_appointment']) ? '1' : '0';
        update_option('yatoon_multi_appointment', $multi_appt);

        // Save booking app mode
        $immersive_mode = isset($_POST['yatoon_booking_immersive_mode']) ? '1' : '0';
        update_option('yatoon_booking_immersive_mode', $immersive_mode);

        // Save guest-together limit
        $max_guests_together = intval($_POST['yatoon_max_guests_together'] ?? 2);
        update_option('yatoon_max_guests_together', max(0, min(10, $max_guests_together)));

        // Public booking horizon. The same limit is enforced by the slot engine
        // and final write validator; this setting cannot be bypassed by AJAX.
        $max_advance_days = intval($_POST['yatoon_max_advance_days'] ?? 90);
        update_option('yatoon_max_advance_days', max(1, min(730, $max_advance_days)));

        // Save latest end hour
        $latest_end_hour = intval($_POST['yatoon_latest_end_hour'] ?? 20);
        update_option('yatoon_latest_end_hour', in_array($latest_end_hour, array(17,18,19,20,21,22)) ? $latest_end_hour : 20);

        // Save scroll offset
        $header_offset = intval($_POST['sbs_header_offset'] ?? 0);
        update_option('yatoon_header_offset', max(0, min(300, $header_offset)));

        // Save auto-confirm bookings toggle
        $auto_confirm = isset($_POST['yatoon_auto_confirm_bookings']) ? '1' : '0';
        update_option('yatoon_auto_confirm_bookings', $auto_confirm);

        wp_safe_redirect(admin_url('admin.php?page=yatoon-booking-system&tab=hours&saved=1'));
        exit;
    }

    /**
     * AJAX: update option name and price
     */
    public function ajax_save_general_settings() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        $custom_theme_changed = $this->request_changes_custom_theme();

        // Platform
        if ( isset($_POST['yatoon_active_platform']) ) {
            $platform = sanitize_key(wp_unslash($_POST['yatoon_active_platform']));
            if ( ! YATOON_License::is_pro() ) {
                $platform = 'local';
            }
            if ( in_array($platform, array('square', 'vagaro', 'local'), true) ) {
                update_option('yatoon_active_platform', $platform);
            }
        }

        // Text / color options (all fields from the general settings tab)
        $text_opts = array(
            // Square / Vagaro API
            'yatoon_booking_template', 'yatoon_square_access_token', 'yatoon_square_location_id', 'yatoon_square_oauth_client_id', 'yatoon_square_oauth_sandbox_client_id', 'yatoon_square_oauth_client_secret',
            'sbs_square_environment', 'yatoon_square_environment',
            'yatoon_sync_interval', 'yatoon_booking_sync_interval', 'yatoon_external_sync_fallback_local',
            'yatoon_vagaro_api_key', 'yatoon_vagaro_client_secret', 'yatoon_vagaro_region', 'yatoon_vagaro_business_id', 'yatoon_vagaro_timezone',
            // Phone / OTP
            'yatoon_phone_mode', 'yatoon_phone_preset_country', 'yatoon_otp_expiry_minutes',
            // Staff portal security
            'yatoon_staff_pin_length', 'yatoon_staff_idle_lock_minutes',
            // Policy & Consent
            'yatoon_policy_title', 'yatoon_policy_text', 'yatoon_policy_ack_label',
            'yatoon_consent_title', 'yatoon_consent_text', 'yatoon_consent_signature_label',
            // Portal
            'yatoon_book_new_url', 'yatoon_portal_url', 'yatoon_portal_label',
            'yatoon_portal_banner_prompt', 'yatoon_portal_banner_bg', 'yatoon_portal_banner_text',
            'yatoon_portal_login_title', 'yatoon_portal_login_subtitle',
            'yatoon_portal_login_brand', 'yatoon_portal_btn_label', 'yatoon_portal_primary_color',
            'yatoon_portal_signin_label', 'yatoon_portal_signin_bg', 'yatoon_portal_signin_text', 'yatoon_portal_signin_panel_bg',
            'yatoon_portal_email_signin_label', 'yatoon_portal_sms_signin_label',
            // Venue / booking copy
            'yatoon_venue_kicker', 'yatoon_public_rating_label',
            'yatoon_venue_pay_later_label', 'yatoon_venue_deposit_label',
            'yatoon_availability_help_text', 'yatoon_latest_end_hour',
            'yatoon_success_next_title', 'yatoon_success_pay_later_text',
            'yatoon_success_deposit_text', 'yatoon_success_followup_text',
            'yatoon_success_action_note',
            'yatoon_rebooking_nudge_text', 'yatoon_rebooking_nudge_btn',
            // Tip
            'yatoon_tip_label', 'yatoon_tip_presets',
            // WhatsApp
            'yatoon_whatsapp_number', 'yatoon_whatsapp_prefill', 'yatoon_whatsapp_label',
            // Booking page colors and color-scheme preferences.
            'yatoon_booking_color_scheme', 'yatoon_admin_color_scheme', 'yatoon_staff_portal_color_scheme',
            'yatoon_price_color', 'yatoon_banner_bg_color', 'yatoon_banner_text_color',
            'yatoon_banner_btn_color', 'yatoon_textus_bg_color', 'yatoon_textus_text_color',
            // Deposit / Stripe
            'yatoon_deposit_type', 'yatoon_deposit_gateway',
            'yatoon_paypal_environment', 'yatoon_paypal_client_id', 'yatoon_paypal_client_secret',
            'yatoon_square_application_id', 'yatoon_square_payment_mode', 'yatoon_square_country_code',
            'yatoon_deposit_stripe_key',
            'yatoon_deposit_stripe_secret', 'yatoon_stripe_webhook_secret',
            'yatoon_square_webhook_signature_key',
            'yatoon_payment_request_url', 'yatoon_square_checkout_url',
            'yatoon_square_app_url', 'yatoon_square_checkout_note',
            'yatoon_square_no_show_fee_note',
            // Business info
            'yatoon_contact_phone', 'yatoon_contact_email',
            'yatoon_business_phone', 'yatoon_business_address', 'yatoon_business_website',
            'sbs_business_phone', 'sbs_business_address', 'sbs_business_website',
            // Tax / VAT and invoicing (4.4.3).
            //
            // NOTE FOR FUTURE FIELDS: the General settings screen has TWO save
            // paths, and a new option must be added to BOTH or it silently
            // never persists:
            //   - this method, reached by wp_ajax_yatoon_save_general_settings
            //     (what the "Save Settings" button actually calls; the button
            //     is type="button" and posts over AJAX)
            //   - handle_save_general(), reached by
            //     admin_post_yatoon_save_general_settings (the no-JS fallback)
            // 4.4.3 originally registered the tax fields only in the second
            // one, so the settings screen accepted them, showed no error, and
            // discarded them.
            'yatoon_tax_label', 'yatoon_tax_registration_id',
            'yatoon_invoice_prefix', 'yatoon_currency',
        );
        $protected_empty_keys = array(
            'yatoon_square_access_token',
			'yatoon_square_oauth_client_secret',
			'yatoon_square_oauth_sandbox_client_id',
            'yatoon_vagaro_api_key',
            'yatoon_vagaro_client_secret',
            'yatoon_deposit_stripe_secret',
            'yatoon_stripe_webhook_secret',
            'yatoon_square_webhook_signature_key',
            'yatoon_twilio_auth_token',
            'yatoon_google_cal_client_secret',
            'yatoon_google_cal_refresh_token',
            'yatoon_paypal_client_secret',
            'yatoon_square_application_id',
        );
        foreach ( $text_opts as $opt ) {
            if ( array_key_exists($opt, $_POST) ) {
                $raw_value = wp_unslash($_POST[ $opt ]);
                $value = ( substr($opt, -6) === '_color' || substr($opt, -7) === '_colour' )
                    ? sanitize_hex_color($raw_value)
                    : sanitize_text_field($raw_value);
                if ( 'yatoon_booking_color_scheme' === $opt ) {
                    $value = in_array( $value, array( 'follow-system', 'light', 'dark' ), true ) ? $value : 'follow-system';
                }
                if ( 'yatoon_booking_template' === $opt ) {
                    $value = sanitize_key( $value );
                    $value = in_array( $value, array( 'custom', 'beauty', 'clean', 'luxury', 'modern', 'festive-red', 'halloween', 'emerald' ), true ) ? $value : 'beauty';
                }
                if ( in_array( $opt, array( 'yatoon_admin_color_scheme', 'yatoon_staff_portal_color_scheme' ), true ) ) {
                    $value = in_array( $value, array( 'light', 'dark' ), true ) ? $value : 'light';
                }
                if ( 'yatoon_paypal_environment' === $opt ) {
                    $value = in_array( sanitize_key( $value ), array( 'live', 'sandbox' ), true ) ? sanitize_key( $value ) : 'live';
                }
                if ( 'yatoon_deposit_gateway' === $opt ) {
                    $value = in_array( sanitize_key( $value ), array( 'stripe', 'paypal', 'woocommerce' ), true ) ? sanitize_key( $value ) : 'stripe';
                }
                if ( 'yatoon_square_payment_mode' === $opt ) {
                    $value = in_array( sanitize_key( $value ), array( 'deposit', 'full' ), true ) ? sanitize_key( $value ) : 'deposit';
                }
                if ( 'yatoon_square_country_code' === $opt ) {
                    $country = strtoupper( sanitize_text_field( $value ) );
                    $value = preg_match( '/^[A-Z]{2}$/', $country ) ? $country : 'US';
                }
                if ( 'yatoon_staff_pin_length' === $opt ) {
                    $value = in_array( (int) $value, array( 4, 6 ), true ) ? (string) (int) $value : '6';
                }
                if ( 'yatoon_staff_idle_lock_minutes' === $opt ) {
                    $value = in_array( (int) $value, array( 0, 2, 5, 10, 30 ), true ) ? (string) (int) $value : '5';
                }
                if ( $value === '' && in_array( $opt, $protected_empty_keys, true ) ) {
                    continue;
                }
                if ( YATOON_Crypto::is_sensitive( $opt ) ) {
                    YATOON_Crypto::update_option( $opt, $value );
                } else {
                    update_option($opt, $value);
                }
            }
        }

        $requested_template = isset( $_POST['yatoon_booking_template'] ) ? sanitize_key( wp_unslash( $_POST['yatoon_booking_template'] ) ) : '';
        if ( $custom_theme_changed && ( '' === $requested_template || 'custom' === $requested_template ) ) {
            update_option( 'yatoon_booking_template', 'custom', false );
            update_option( 'yatoon_custom_theme_pending_save', '1', false );
            yatoon_purge_frontend_caches();
        } elseif ( '' !== $requested_template && 'custom' !== $requested_template ) {
            delete_option( 'yatoon_custom_theme_pending_save' );
            delete_option( 'yatoon_active_custom_theme_id' );
        }

        // Textarea fields (allow line breaks)
        foreach ( array('yatoon_policy_text', 'yatoon_consent_text') as $opt ) {
            if ( array_key_exists($opt, $_POST) ) {
                update_option($opt, sanitize_textarea_field(wp_unslash($_POST[ $opt ])));
            }
        }

        // Sync aliases
        if ( array_key_exists('yatoon_business_phone', $_POST) ) {
            update_option('sbs_business_phone', sanitize_text_field(wp_unslash($_POST['yatoon_business_phone'])));
        }
        if ( array_key_exists('yatoon_business_address', $_POST) ) {
            update_option('sbs_business_address', sanitize_text_field(wp_unslash($_POST['yatoon_business_address'])));
        }
        if ( array_key_exists('yatoon_business_website', $_POST) ) {
            update_option('sbs_business_website', sanitize_text_field(wp_unslash($_POST['yatoon_business_website'])));
        }

        // Numeric fields
        if ( array_key_exists('yatoon_deposit_amount', $_POST) ) {
            update_option('yatoon_deposit_amount', max(0, floatval(wp_unslash($_POST['yatoon_deposit_amount']))));
        }
        if ( array_key_exists('yatoon_square_no_show_fee_amount', $_POST) ) {
            update_option('yatoon_square_no_show_fee_amount', max(0, floatval(wp_unslash($_POST['yatoon_square_no_show_fee_amount']))));
        }
        if ( array_key_exists('yatoon_max_guests_together', $_POST) ) {
            update_option('yatoon_max_guests_together', max(0, min(10, intval(wp_unslash($_POST['yatoon_max_guests_together'])))));
        }
        // 4.4.3: tax rate is a percentage, clamped the same way YATOON_Tax does.
        if ( array_key_exists('yatoon_tax_rate', $_POST) ) {
            update_option('yatoon_tax_rate', max(0, min(100, floatval(wp_unslash($_POST['yatoon_tax_rate'])))));
        }

        // Checkboxes - ONLY fields that are actually in the General tab form.
        // Do NOT include fields from Email/SMS/Hours/Calendar tabs here; saving
        // General would otherwise force-clear those options because they are
        // absent from the POST payload.
        $checkboxes = array(
            // Sync
            'yatoon_auto_sync_enabled', 'yatoon_booking_sync_enabled', 'yatoon_external_sync_fallback_local', 'yatoon_booking_snowfall_enabled', 'yatoon_booking_bats_enabled', 'yatoon_booking_pumpkins_enabled', 'yatoon_booking_emerald_effect_enabled',
            'yatoon_square_no_show_fee_enabled',
            // PWA (general tab)
            'yatoon_pwa_enabled', 'yatoon_show_advanced_menu', 'yatoon_test_booking_mode',
            // Phone / OTP (general tab)
            'yatoon_phone_required', 'yatoon_verify_email_otp', 'yatoon_verify_sms_otp',
            // Policy & Consent (general tab)
            'yatoon_policy_enabled', 'yatoon_policy_require_ack',
            'yatoon_consent_enabled',
            // Waitlist (general tab)
            'yatoon_waitlist_enabled', 'yatoon_waitlist_auto_notify', 'yatoon_waitlist_claim_minutes',
            // Multi-location (general tab)
            'yatoon_multi_location_enabled',
            // Tax / VAT and invoicing (4.4.3) - see the note in $text_opts.
            'yatoon_tax_enabled', 'yatoon_tax_prices_include', 'yatoon_invoice_enabled',
            // Availability display (general tab)
            'yatoon_show_next_opening', 'yatoon_show_availability_source_note',
            'yatoon_allow_design_upload',
            // Success screen (general tab)
            'yatoon_show_success_next', 'yatoon_show_venue_hero',
            // Checkout (general tab)
            'yatoon_tip_enabled', 'yatoon_gift_card_enabled', 'yatoon_enable_coupons',
            // Portal banner (general tab)
            'yatoon_show_portal_banner', 'yatoon_portal_new_tab',
            'yatoon_portal_email_login_enabled', 'yatoon_portal_sms_login_enabled',
            'yatoon_portal_change_service_enabled',
            // Ratings (general tab)
            'yatoon_show_ratings_on_cards',
            // Deposit (general tab)
            'yatoon_deposit_enabled',
            // WhatsApp / Text Us (general tab)
            'yatoon_whatsapp_enabled', 'yatoon_text_us_enabled',
            // External phone picker assets (general tab)
            'yatoon_load_external_phone_assets',
        );
        foreach ( $checkboxes as $opt ) {
            // Full-form saves explicitly submit unchecked boxes as an empty
            // value. Partial actions (for example, Save Platform) omit every
            // unrelated checkbox and must not silently turn them all off.
            if ( array_key_exists( $opt, $_POST ) ) {
                update_option($opt, !empty($_POST[ $opt ]) ? '1' : '');
            }
        }

        if ( class_exists('YATOON_Cron') ) { YATOON_Cron::maybe_reschedule_booking_sync();
        }

        wp_send_json_success(array('message' => __( 'Settings saved!', 'yatoon-booking-system' )));
    }

    public function ajax_update_option() {
        check_ajax_referer('yatoon_option', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $option_id      = isset($_POST['option_id'])      ? intval($_POST['option_id'])          : 0;
        $name           = isset($_POST['name'])           ? sanitize_text_field( wp_unslash( $_POST['name'] ) )   : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $price          = isset($_POST['price'])          ? floatval($_POST['price'])             : 0;
        $group_name     = isset($_POST['group_name'])     ? sanitize_text_field( wp_unslash( $_POST['group_name'] ) ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $badge_label    = isset($_POST['badge_label'])    ? sanitize_key( wp_unslash( $_POST['badge_label'] ) ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $duration_minutes = isset($_POST['duration_minutes']) ? intval($_POST['duration_minutes']) : null;
        // JS sends price_modifier = absolute_price - base_price
        $has_modifier   = isset($_POST['price_modifier']);
        $price_modifier = $has_modifier ? floatval($_POST['price_modifier']) : null;

        if (!$option_id || empty($name) || $price < 0) {
            wp_send_json_error(__( 'Invalid data', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );
        $badge_columns = yatoon_db_get_col('SHOW COLUMNS FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . "` LIKE 'badge_label'");
        if (empty($badge_columns)) {
            wp_send_json_error( __( 'The database upgrade is incomplete. Open Yatoon Operations and retry migrations.', 'yatoon-booking-system' ) );
        }

        $existing_option = yatoon_db_get_row( $wpdb->prepare(
            "SELECT o.id, o.square_id, o.name, o.duration_minutes, o.price_modifier, o.group_name, s.price AS base_price
             FROM {$table} o INNER JOIN {$wpdb->prefix}yatoon_services s ON s.id = o.service_id
             WHERE o.id = %d LIMIT 1",
            $option_id
        ) );
        if ( ! $existing_option ) {
            wp_send_json_error( __( 'Option not found', 'yatoon-booking-system' ) );
        }

        $effective_group = $group_name !== null ? $group_name : $existing_option->group_name;
        if ( $duration_minutes !== null && ( $duration_minutes < 0 || ( 'Add-on' !== $effective_group && $duration_minutes < 1 ) ) ) {
            wp_send_json_error( __( 'Main options need at least 1 minute; add-ons may be 0 minutes or longer.', 'yatoon-booking-system' ) );
        }

        // If price_modifier not sent, compute it from the service base price.
        // Add-on options stack on top of whatever Main option is selected, so their
        // modifier must be the flat amount to add - not relative to the base price
        // (that formula is only correct for Main options).
        if ($price_modifier === null) {
            $price_modifier = $effective_group === 'Add-on' ? $price : ( $price - (float) $existing_option->base_price );
        }

        $update_data   = array('name' => $name, 'price_modifier' => $price_modifier);
        $update_format = array('%s', '%f');
        if ($group_name !== null) {
            $update_data['group_name']   = $group_name === '' ? null : $group_name;
            $update_format[]             = '%s';
        }
        if ($badge_label !== null) {
            $allowed_badges = array('', 'recommended', 'popular', 'addon', 'none');
            $update_data['badge_label'] = in_array($badge_label, $allowed_badges, true) ? $badge_label : '';
            $update_format[]            = '%s';
        }
        if ($duration_minutes !== null) {
            $update_data['duration_minutes'] = $duration_minutes;
            $update_format[]                 = '%d';
        }
        $result = yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $table,
            $update_data,
            array('id' => $option_id),
            $update_format,
            array('%d')
        );

        if ($result !== false) {
            if ( ! empty( $existing_option->square_id ) ) {
                $changes = array();
                if ( $name !== (string) $existing_option->name ) {
                    $changes['name'] = $name;
                }
                if ( $duration_minutes !== null && $duration_minutes !== (int) $existing_option->duration_minutes ) {
                    $changes['duration_minutes'] = $duration_minutes;
                }
                if ( abs( (float) $price_modifier - (float) $existing_option->price_modifier ) >= 0.005 ) {
                    $changes['price'] = round( $price, 2 );
                }
                if ( $changes ) {
                    $overrides = get_option( 'yatoon_square_option_local_overrides', array() );
                    $overrides = is_array( $overrides ) ? $overrides : array();
                    $key = (string) $option_id;
                    $overrides[ $key ] = array_merge( isset( $overrides[ $key ] ) && is_array( $overrides[ $key ] ) ? $overrides[ $key ] : array(), $changes );
                    update_option( 'yatoon_square_option_local_overrides', $overrides, false );
                    if ( get_option( 'yatoon_square_option_local_overrides', array() ) !== $overrides ) {
                        wp_send_json_error( __( 'Option changed, but its Square sync protection could not be saved. Please retry.', 'yatoon-booking-system' ) );
                    }
                }
            }
            wp_send_json_success(array('message' => __( 'Option updated successfully', 'yatoon-booking-system' ), 'price_modifier' => $price_modifier));
        } else {
            wp_send_json_error(__( 'Failed to update option: ', 'yatoon-booking-system' ) . $wpdb->last_error);
        }
    }

    /**
     * AJAX: get staff service list
     */
    /**
     * AJAX: get all Add-on options from a source service (for copy-as-addon feature)
     */
    /**
     * AJAX: delete a service option row
     */
    public function ajax_delete_option() {
        check_ajax_referer('yatoon_option', 'nonce');
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' )); }

        $option_id = isset($_POST['option_id']) ? intval($_POST['option_id']) : 0;
        if (!$option_id) {
            wp_send_json_error(__( 'Invalid option_id', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = yatoon_db_delete($table, array('id' => $option_id), array('%d'));
        if ($result !== false) {
            $overrides = get_option( 'yatoon_square_option_local_overrides', array() );
            if ( is_array( $overrides ) && isset( $overrides[ (string) $option_id ] ) ) {
                unset( $overrides[ (string) $option_id ] );
                update_option( 'yatoon_square_option_local_overrides', $overrides, false );
            }
            wp_send_json_success(array('message' => __( 'Option deleted', 'yatoon-booking-system' )));
        } else {
            wp_send_json_error(__( 'Failed to delete: ', 'yatoon-booking-system' ) . $wpdb->last_error);
        }
    }

    public function ajax_save_calendar_staff_filter() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }
        $raw = isset($_POST['hidden_staff']) ? sanitize_text_field(wp_unslash($_POST['hidden_staff'])) : '';
        // Validate: only digits and commas
        if ($raw !== '' && !preg_match('/^[\d,]+$/', $raw)) { wp_send_json_error(__( 'Invalid input', 'yatoon-booking-system' ));
        }
        update_option('yatoon_calendar_hidden_staff', $raw);
        wp_send_json_success();
    }

    public function ajax_save_calendar_timezone() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }
        $tz = isset($_POST['timezone']) ? sanitize_text_field(wp_unslash($_POST['timezone'])) : '';
        // Validate against known PHP timezone identifiers
        if (!in_array($tz, timezone_identifiers_list(), true)) { wp_send_json_error(__( 'Invalid timezone', 'yatoon-booking-system' ));
        }
        update_option('yatoon_calendar_timezone', $tz);
        wp_send_json_success();
    }
}
