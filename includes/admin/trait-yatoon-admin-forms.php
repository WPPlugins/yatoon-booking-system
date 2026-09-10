<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Custom booking form fields and service packages.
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

trait YATOON_Admin_Forms {

    // -- Form fields AJAX ------------------------------------------------------

    public function ajax_save_form_field() {
        check_ajax_referer('yatoon_form_fields', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_form_fields' );
        $id    = absint($_POST['id'] ?? 0);
        $label = sanitize_text_field(wp_unslash($_POST['label'] ?? ''));
        if (!$label) { wp_send_json_error(array('message' => __( 'Label required', 'yatoon-booking-system' )));
        }
        $type    = sanitize_key($_POST['type'] ?? 'text');
        $allowed = array('text','textarea','select','checkbox','radio','url');
        if (!in_array($type, $allowed, true)) { $type = 'text';
        }
        $field_key   = 'cf_' . sanitize_key(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)));
        $placeholder = sanitize_text_field(wp_unslash($_POST['placeholder'] ?? ''));
        $options     = sanitize_textarea_field(wp_unslash($_POST['options'] ?? ''));
        $required    = intval($_POST['required'] ?? 0);
        if ($id > 0) {
            yatoon_db_update($table, compact('label','type','field_key','placeholder','options','required'), array('id' => $id));
        } else {
            $max = intval(yatoon_db_get_var('SELECT MAX(sort_order) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ''));
            yatoon_db_insert($table, array('label'=>$label,'type'=>$type,'field_key'=>$field_key,'placeholder'=>$placeholder,'options'=>$options,'required'=>$required,'sort_order'=>$max+1,'is_active'=>1));
        }
        wp_send_json_success();
    }

    public function ajax_delete_form_field() {
        check_ajax_referer('yatoon_form_fields', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        global $wpdb;
        yatoon_db_delete($wpdb->prefix . 'yatoon_form_fields', array('id' => absint($_POST['id'] ?? 0)));
        wp_send_json_success();
    }

    public function ajax_toggle_form_field() {
        check_ajax_referer('yatoon_form_fields', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        global $wpdb;
        yatoon_db_update($wpdb->prefix . 'yatoon_form_fields', array('is_active' => intval($_POST['is_active'] ?? 0)), array('id' => absint($_POST['id'] ?? 0)));
        wp_send_json_success();
    }

    public function ajax_reorder_form_fields() {
        check_ajax_referer('yatoon_form_fields', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_form_fields' );
        $ids   = array_map('absint', explode(',', sanitize_text_field(wp_unslash($_POST['order'] ?? ''))));
        foreach ($ids as $i => $id) {
            if ($id) { yatoon_db_update($table, array('sort_order' => $i), array('id' => $id));
            }
        }
        wp_send_json_success();
    }

    // -- Packages AJAX ---------------------------------------------------------

    public function ajax_save_package() {
        check_ajax_referer('yatoon_packages', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { wp_send_json_error();
        }
        if (!( class_exists('YATOON_License') && YATOON_License::is_pro() )) { wp_send_json_error(array('message' => __( 'Pro required', 'yatoon-booking-system' )));
        }
        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_packages' );
        $id    = absint($_POST['id'] ?? 0);
        $data  = array(
            'name'           => sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
            'description'    => sanitize_textarea_field(wp_unslash($_POST['description'] ?? '')),
            'service_id'     => absint($_POST['service_id'] ?? 0),
            'sessions_total' => max(2, intval($_POST['sessions_total'] ?? 5)),
            'price'          => max(0, floatval($_POST['price'] ?? 0)),
            'expiry_days'    => max(30, intval($_POST['expiry_days'] ?? 180)),
            'is_active'      => 1,
        );
        if (!$data['name']) { wp_send_json_error(array('message' => __( 'Name required', 'yatoon-booking-system' )));
        }
        if ($id > 0) { yatoon_db_update($table, $data, array('id' => $id)); }
        else { yatoon_db_insert($table, $data); }
        wp_send_json_success();
    }

    public function ajax_delete_package() {
        check_ajax_referer('yatoon_packages', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { wp_send_json_error();
        }
        global $wpdb;
        yatoon_db_delete($wpdb->prefix . 'yatoon_packages', array('id' => absint($_POST['id'] ?? 0)));
        wp_send_json_success();
    }

    public function ajax_toggle_package() {
        check_ajax_referer('yatoon_packages', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { wp_send_json_error();
        }
        global $wpdb;
        yatoon_db_update($wpdb->prefix . 'yatoon_packages', array('is_active' => intval($_POST['is_active'] ?? 0)), array('id' => absint($_POST['id'] ?? 0)));
        wp_send_json_success();
    }
}
