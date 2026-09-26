<?php
/**
 * Focused regression tests for REST data minimization and automation keys.
 * Run from the repository's WordPress PHPUnit harness with the plugin loaded.
 */

if ( ! class_exists( 'YATOON_REST_API' ) && file_exists( dirname( __DIR__ ) . '/includes/class-yatoon-rest-api.php' ) ) {
    require_once dirname( __DIR__ ) . '/includes/class-yatoon-rest-api.php';
}
if ( ! class_exists( 'YATOON_Zapier' ) && file_exists( dirname( __DIR__ ) . '/includes/pro/class-yatoon-zapier.php' ) ) {
    require_once dirname( __DIR__ ) . '/includes/pro/class-yatoon-zapier.php';
}
if ( ! class_exists( 'YATOON_SaaS_Import' ) && file_exists( dirname( __DIR__ ) . '/includes/class-yatoon-saas-import.php' ) ) {
    require_once dirname( __DIR__ ) . '/includes/class-yatoon-saas-import.php';
}

class Yatoon_REST_Data_Controls_Test extends WP_UnitTestCase {

    public function test_booking_response_hides_personal_fields_by_default() {
        $method = new ReflectionMethod( 'YATOON_REST_API', 'public_booking_row' );
        $method->setAccessible( true );
        $row = $method->invoke( null, array(
            'id' => 17,
            'status' => 'confirmed',
            'customer_name' => 'Private Customer',
            'customer_email' => 'private@example.test',
            'customer_phone' => '+13175550142',
            'notes' => 'Private note',
            'payment_note' => 'Private payment note',
            'payment_status' => 'paid',
            'deposit_intent_id' => 'pi_private',
            'virtual_meeting_url' => 'https://meet.example.test/private',
            'consent_text_snapshot' => 'Private consent text',
            'design_image_url' => 'https://example.test/private-image.jpg',
            'manage_token' => 'never-return-this',
            'design_upload_token' => 'never-return-this-either',
        ) );

        $this->assertSame( 17, $row['id'] );
        $this->assertSame( 'confirmed', $row['status'] );
        foreach ( array( 'customer_name', 'customer_email', 'customer_phone', 'notes', 'payment_note', 'payment_status', 'deposit_intent_id', 'virtual_meeting_url', 'consent_text_snapshot', 'design_image_url', 'manage_token', 'design_upload_token' ) as $field ) {
            $this->assertArrayNotHasKey( $field, $row );
        }
    }

    public function test_explicit_sensitive_booking_read_requires_customer_capability() {
        $user_id = self::factory()->user->create();
        wp_set_current_user( $user_id );
        $request = new WP_REST_Request( 'GET', '/yatoon/v1/bookings/17' );
        $request->set_param( 'include_sensitive', true );
        $method = new ReflectionMethod( 'YATOON_REST_API', 'public_booking_row' );
        $method->setAccessible( true );
        $result = $method->invoke( null, array( 'id' => 17, 'customer_email' => 'private@example.test' ), $request );
        $this->assertWPError( $result );
        $this->assertSame( 'yatoon_sensitive_data_forbidden', $result->get_error_code() );
    }

    public function test_unauthorized_sensitive_response_is_rejected_before_any_write() {
        $user_id = self::factory()->user->create();
        wp_set_current_user( $user_id );

        $create = new WP_REST_Request( 'POST', '/yatoon/v1/bookings' );
        $create->set_param( 'include_sensitive', true );
        $result = YATOON_REST_API::create_booking( $create );
        $this->assertWPError( $result );
        $this->assertSame( 'yatoon_sensitive_data_forbidden', $result->get_error_code() );

        $update = new WP_REST_Request( 'PATCH', '/yatoon/v1/bookings/17' );
        $update->set_param( 'include_sensitive', true );
        $result = YATOON_REST_API::update_booking( $update );
        $this->assertWPError( $result );
        $this->assertSame( 'yatoon_sensitive_data_forbidden', $result->get_error_code() );

        $customer = new WP_REST_Request( 'POST', '/yatoon/v1/customers' );
        $customer->set_param( 'include_sensitive', true );
        $result = YATOON_REST_API::create_entity( 'customers', $customer );
        $this->assertWPError( $result );
        $this->assertSame( 'yatoon_sensitive_data_forbidden', $result->get_error_code() );
    }

    public function test_explicit_sensitive_booking_read_is_available_to_customer_manager() {
        $user_id = self::factory()->user->create();
        $user = get_user_by( 'id', $user_id );
        $user->add_cap( 'yatoon_manage_clients' );
        wp_set_current_user( $user_id );
        $request = new WP_REST_Request( 'GET', '/yatoon/v1/bookings/17' );
        $request->set_param( 'include_sensitive', true );
        $method = new ReflectionMethod( 'YATOON_REST_API', 'public_booking_row' );
        $method->setAccessible( true );
        $row = $method->invoke( null, array( 'id' => 17, 'customer_email' => 'private@example.test' ), $request );
        $this->assertSame( 'private@example.test', $row['customer_email'] );
    }

    public function test_customer_response_hides_tags_and_preferences_by_default() {
        $method = new ReflectionMethod( 'YATOON_REST_API', 'public_entity_row' );
        $method->setAccessible( true );
        $row = $method->invoke( null, 'customers', array(
            'id' => 23,
            'customer_name' => 'Private Customer',
            'customer_email' => 'private@example.test',
            'allergies' => 'Private allergy',
            'preferences' => 'Private preference',
            'preferred_staff' => 'Private preference',
            'tags' => 'VIP',
            'created_at' => '2026-09-23 10:00:00',
        ) );
        $this->assertSame( array( 'id' => 23, 'created_at' => '2026-09-23 10:00:00' ), $row );
    }

    public function test_new_api_key_stores_only_selected_scopes_and_expiry() {
        if ( ! class_exists( 'YATOON_Zapier' ) ) {
            $this->markTestSkipped( 'Automation keys are available in Pro.' );
        }
        $user_id = self::factory()->user->create();
        $previous_keys = get_option( YATOON_Zapier::KEY_OPTION, null );
        update_option( YATOON_Zapier::KEY_OPTION, array(), false );
        try {
            $issued = YATOON_Zapier::create_key( 'Regression test', $user_id, array( 'bookings_read', 'sensitive_data' ), 30 );
            $this->assertNotWPError( $issued );
            $this->assertArrayHasKey( 'secret', $issued );
            $stored = get_option( YATOON_Zapier::KEY_OPTION );
            $this->assertSame( array( 'bookings_read', 'sensitive_data' ), $stored[0]['scopes'] );
            $this->assertGreaterThan( time() + ( 29 * DAY_IN_SECONDS ), $stored[0]['expires_at'] );
            $this->assertArrayNotHasKey( 'secret', $stored[0] );
        } finally {
            if ( null === $previous_keys ) { delete_option( YATOON_Zapier::KEY_OPTION ); }
            else { update_option( YATOON_Zapier::KEY_OPTION, $previous_keys, false ); }
        }
    }

    public function test_api_key_scope_route_map_denies_unknown_routes() {
        if ( ! class_exists( 'YATOON_Zapier' ) ) {
            $this->markTestSkipped( 'Automation scopes are available in Pro.' );
        }
        $this->assertSame( 'bookings_read', YATOON_Zapier::required_scope( 'yatoon/v1/bookings', 'GET' ) );
        $this->assertSame( 'bookings_write', YATOON_Zapier::required_scope( 'yatoon/v1/bookings/17', 'PATCH' ) );
        $this->assertSame( 'commerce_refund', YATOON_Zapier::required_scope( 'yatoon/v1/orders/5/refunds', 'POST' ) );
        $this->assertSame( '', YATOON_Zapier::required_scope( 'yatoon/v1/unmapped', 'GET' ) );
    }

    public function test_new_api_key_defaults_to_automation_only() {
        if ( ! class_exists( 'YATOON_Zapier' ) ) {
            $this->markTestSkipped( 'Automation keys are available in Pro.' );
        }
        $this->assertSame( array( 'automation' ), YATOON_Zapier::default_scopes() );
        $this->assertNotContains( 'sensitive_data', YATOON_Zapier::default_scopes() );
        $this->assertNotContains( 'bookings_write', YATOON_Zapier::default_scopes() );
    }

    public function test_legacy_api_keys_get_a_rotation_deadline_without_scope_breakage() {
        if ( ! class_exists( 'YATOON_Zapier' ) ) {
            $this->markTestSkipped( 'Automation keys are available in Pro.' );
        }
        $previous_keys = get_option( YATOON_Zapier::KEY_OPTION, null );
        update_option( YATOON_Zapier::KEY_OPTION, array( array(
            'id' => 'legacy-key',
            'hash' => hash( 'sha256', 'ytk_legacy-secret' ),
            'user_id' => 1,
            'created_at' => current_time( 'mysql' ),
        ) ), false );
        try {
            YATOON_Zapier::migrate_legacy_keys();
            $migrated = get_option( YATOON_Zapier::KEY_OPTION );
            $this->assertSame( array( 'legacy' ), $migrated[0]['scopes'] );
            $this->assertGreaterThan( time() + ( 89 * DAY_IN_SECONDS ), $migrated[0]['expires_at'] );
        } finally {
            if ( null === $previous_keys ) { delete_option( YATOON_Zapier::KEY_OPTION ); }
            else { update_option( YATOON_Zapier::KEY_OPTION, $previous_keys, false ); }
        }
    }

    public function test_imported_booking_end_uses_business_timezone_not_php_default() {
        if ( ! class_exists( 'YATOON_SaaS_Import' ) ) {
            $this->markTestSkipped( 'CSV migration is unavailable.' );
        }
        $old_timezone = get_option( 'timezone_string' );
        $old_php_timezone = date_default_timezone_get();
        update_option( 'timezone_string', 'America/Indiana/Indianapolis' );
        date_default_timezone_set( 'UTC' );
        try {
            $this->assertSame( '2026-02-02 11:30:00', YATOON_SaaS_Import::imported_end_datetime( '2026-02-02 10:00:00', 90 ) );
        } finally {
            update_option( 'timezone_string', $old_timezone );
            date_default_timezone_set( $old_php_timezone );
        }
    }
}
