<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * The manage-appointment page itself.
 *
 * Extracted from class-yatoon-manage-booking.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait Yatoon_Manage_Render {

    // --- Shortcode -----------------------------------------------------------

    public function enqueue_assets() {
        $token = $this->get_request_token();
        if ( empty( $token ) ) { return;
        }
        $manage_js_rel  = 'assets/js/manage-booking' . YATOON_ASSET_SUFFIX . '.js';
        $manage_css_rel = 'assets/css/manage-booking' . YATOON_ASSET_SUFFIX . '.css';
        $manage_js_path = YATOON_PLUGIN_DIR . $manage_js_rel;
        $manage_css_path = YATOON_PLUGIN_DIR . $manage_css_rel;
        $manage_js_ver  = file_exists( $manage_js_path ) ? (string) filemtime( $manage_js_path ) : SBS_VERSION;
        $manage_css_ver = file_exists( $manage_css_path ) ? (string) filemtime( $manage_css_path ) : SBS_VERSION;
        wp_enqueue_script(
            'yatoon-manage-booking',
            SBS_PLUGIN_URL . $manage_js_rel,
            array( 'jquery' ),
            $manage_js_ver,
            true
        );
        yatoon_set_script_i18n( 'yatoon-manage-booking' );
        wp_localize_script( 'yatoon-manage-booking', 'yatoonManage', array(
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'yatoon_manage_booking' ),
            'token'   => $token,
            'bookUrl' => esc_url_raw( get_option( 'yatoon_book_new_url', '' ) ?: home_url( '/' ) ),
            'portalUrl' => esc_url_raw( class_exists( 'YATOON_Customer_Portal' ) ? YATOON_Customer_Portal::portal_url() : get_option( 'yatoon_portal_url', '' ) ),
            'i18n'    => array(
                'cancel_confirm'     => __( 'Are you sure you want to cancel this entire appointment? This cannot be undone.', 'yatoon-booking-system' ),
                'reschedule_confirm' => __( 'Confirm reschedule to the selected time?', 'yatoon-booking-system' ),
                'loading'            => __( 'Loading...', 'yatoon-booking-system' ),
                'select_slot'        => __( 'Please select a new time slot.', 'yatoon-booking-system' ),
                'change_services'    => __( 'Change Services', 'yatoon-booking-system' ),
                'whole_service'      => __( 'Whole service', 'yatoon-booking-system' ),
            ),
        ) );
        wp_enqueue_style(
            'yatoon-manage-booking',
            SBS_PLUGIN_URL . $manage_css_rel,
            array(),
            $manage_css_ver
        );
        wp_enqueue_style(
            'yatoon-apple-polish',
            SBS_PLUGIN_URL . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css',
            array( 'yatoon-manage-booking' ),
            SBS_VERSION
        );
        wp_enqueue_style(
            'yatoon-design-system',
            SBS_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css',
            array( 'yatoon-apple-polish' ),
            SBS_VERSION
        );
        wp_add_inline_style( 'yatoon-apple-polish', yatoon_apple_polish_inline_css() );
    }

    public function render_shortcode( $atts ) {
        $token = $this->get_request_token();

        if ( empty( $token ) ) {
            return '<div class="yatoon-manage-wrap"><p>' . esc_html__( 'No booking token provided. Please use the link from your confirmation email.', 'yatoon-booking-system' ) . '</p></div>';
        }

        $booking = $this->get_booking_by_token( $token );

        if ( ! $booking ) {
            return '<div class="yatoon-manage-wrap"><p class="yatoon-manage-error">' . esc_html__( 'This link is invalid or has expired. Please contact us directly to make changes.', 'yatoon-booking-system' ) . '</p></div>';
        }
        $booking = $this->refresh_external_status_if_needed( $booking );

        $business_name  = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $business_phone = get_option( 'yatoon_contact_phone', '' );
        $primary_color  = get_option( 'yatoon_primary_color', '#ec4899' );

        $local_tz   = $this->get_booking_timezone( $booking );
        $start_dt   = $this->parse_booking_datetime( $booking->start_time, $local_tz );
        $end_dt     = $this->parse_booking_datetime( $booking->end_time, $local_tz );

        // Fetch the full booking group so customers see and cancel the complete appointment.
        $group_bookings        = $this->get_related_bookings( $booking, false );
        $active_group_bookings = $this->get_related_bookings( $booking, true );
        $display_bookings      = ! empty( $active_group_bookings ) ? $active_group_bookings : $group_bookings;

        if ( ! $start_dt || ! $end_dt ) {
            return '<div class="yatoon-manage-wrap"><p class="yatoon-manage-error">' . esc_html__( 'This booking could not be loaded because its date or time is invalid.', 'yatoon-booking-system' ) . '</p></div>';
        }

        // A multi-service appointment spans every related row. The token may
        // point at the first row, whose end_time only covers that one service,
        // so derive the customer-facing date/time from the complete group.
        foreach ( $display_bookings as $display_booking ) {
            $display_start = $this->parse_booking_datetime( $display_booking->start_time ?? '', $local_tz );
            $display_end   = $this->parse_booking_datetime( $display_booking->end_time ?? '', $local_tz );
            if ( $display_start && $display_start < $start_dt ) {
                $start_dt = $display_start;
            }
            if ( $display_end && $display_end > $end_dt ) {
                $end_dt = $display_end;
            }
        }

        $is_cancelled    = empty( $active_group_bookings );
        $is_past         = $start_dt < new DateTime( 'now', $local_tz );
        $can_cancel      = ! $is_cancelled && ! $is_past;
        $reschedule_on   = get_option( 'yatoon_manage_allow_reschedule', '1' ) === '1';
        $can_reschedule  = $can_cancel && $reschedule_on;
        $can_change_services = $can_cancel && ( ! function_exists( 'yatoon_is_pro' ) || yatoon_is_pro() );

        // 4.7.2: a Vagaro-backed appointment is refused by every write endpoint
        // (cancel, reschedule, change services) because Vagaro exposes no public
        // write API for an existing appointment. Decide that here rather than
        // after the customer has picked a new time: showing a button that always
        // ends in "not available yet" is worse than not showing it at all.
        $external_locked = false;
        if ( function_exists( 'yatoon_external_selfservice_blocked' ) ) {
            $platform_now = $this->get_active_platform();
            foreach ( ( ! empty( $active_group_bookings ) ? $active_group_bookings : array( $booking ) ) as $scan_row ) {
                if ( yatoon_external_selfservice_blocked( $scan_row, $platform_now ) ) {
                    $external_locked = true;
                    break;
                }
            }
        }
        if ( $external_locked ) {
            $can_cancel          = false;
            $can_reschedule      = false;
            $can_change_services = false;
        }

        $display_status  = $is_cancelled ? 'cancelled' : ( ! empty( $active_group_bookings[0]->status ) ? $active_group_bookings[0]->status : $booking->status );
        $can_pick_cancel = $can_cancel && count( $active_group_bookings ) > 1;

        // Lead time check
        $min_hours = intval( get_option( 'yatoon_manage_min_hours_before', 2 ) );
        if ( $min_hours > 0 ) {
            $cutoff = new DateTime( 'now', $local_tz );
            $cutoff->modify( "+{$min_hours} hours" );
            if ( $start_dt <= $cutoff ) {
                $can_cancel     = false;
                $can_reschedule = false;
                $can_change_services = false;
            }
        }

        $min_reschedule_dt = new DateTime( 'now', $local_tz );
        $min_reschedule_dt->setTime( 0, 0, 0 );
        $min_reschedule_dt->modify( '+1 day' );
        $max_reschedule_dt = clone $min_reschedule_dt;
        $max_reschedule_dt->modify( '+59 days' );
        $default_reschedule_dt = clone $start_dt;
        $default_reschedule_dt->setTime( 0, 0, 0 );
        if ( $default_reschedule_dt < $min_reschedule_dt ) {
            $default_reschedule_dt = clone $min_reschedule_dt;
        } elseif ( $default_reschedule_dt > $max_reschedule_dt ) {
            $default_reschedule_dt = clone $max_reschedule_dt;
        }

        ob_start();
        ?>
        <div class="yatoon-manage-wrap" style="--yatoon-primary:<?php echo esc_attr( $primary_color ); ?>">

            <div class="yatoon-manage-card">
                <div class="yatoon-manage-header">
                    <h2><?php echo esc_html( $business_name ); ?></h2>
                    <p class="yatoon-manage-subtitle"><?php esc_html_e( 'Manage Your Appointment', 'yatoon-booking-system' ); ?></p>
                </div>

                <div class="yatoon-manage-details">
                    <?php
                    // Whose service is whose. Only named when the visit actually
                    // holds more than one person - a single-person appointment
                    // does not need "You" stamped on every line.
                    $visit_guests = array();
                    foreach ( $display_bookings as $guest_probe ) {
                        $probe_label = trim( (string) ( $guest_probe->guest_label ?? '' ) );
                        $visit_guests[ ( '' === $probe_label || 'Me' === $probe_label ) ? 'Me' : $probe_label ] = true;
                    }
                    $name_the_guest = count( $visit_guests ) > 1;
                    ?>
                    <div class="yatoon-manage-row"><span class="ymr-label"><?php esc_html_e( 'Services', 'yatoon-booking-system' ); ?></span><span class="ymr-value">
                        <?php foreach ( $display_bookings as $idx => $group_item ) : ?>
                            <?php
                            $group_start = $this->parse_booking_datetime( $group_item->start_time, $local_tz );
                            $group_end   = $this->parse_booking_datetime( $group_item->end_time, $local_tz );
                            $addon_labels = $this->get_booking_addon_labels( $group_item->id, $group_item->service_name ?? '' );
                            $item_guest   = trim( (string) ( $group_item->guest_label ?? '' ) );
                            $item_guest   = ( '' === $item_guest || 'Me' === $item_guest )
                                ? __( 'You', 'yatoon-booking-system' )
                                : $item_guest;
                            ?>
                            <span class="yatoon-manage-service-row" data-booking-id="<?php echo esc_attr( intval( $group_item->id ) ); ?>" data-service-id="<?php echo esc_attr( intval( $group_item->service_id ) ); ?>" style="display:block;margin-bottom:6px;">
                                <?php if ( $can_pick_cancel && ! $this->is_cancelled_status( $group_item->status ) ) : ?>
                                    <label class="yatoon-cancel-choice">
                                        <input type="checkbox" class="yatoon-cancel-item" value="<?php echo esc_attr( intval( $group_item->id ) ); ?>" checked>
                                        <span>
                                <?php endif; ?>
                                <?php echo esc_html( ( $idx + 1 ) . '. ' . ( $name_the_guest ? $item_guest . ' · ' : '' ) . ( $group_item->service_name ?? '-' ) ); ?>
                                <?php if ( $addon_labels ) : ?>
                                    <?php echo esc_html( ' + ' . implode( ' + ', $addon_labels ) ); ?>
                                <?php endif; ?>
                                <?php if ( ! empty( $group_item->staff_name ) ) : ?>
                                    <?php echo esc_html( ' - ' . $group_item->staff_name ); ?>
                                <?php endif; ?>
                                <?php if ( $group_start && $group_end ) : ?>
                                    <small style="display:block;color:#6b7280;"><?php echo esc_html( $group_start->format( 'g:i A' ) . ' - ' . $group_end->format( 'g:i A' ) ); ?></small>
                                <?php endif; ?>
                                <?php if ( $can_pick_cancel && ! $this->is_cancelled_status( $group_item->status ) ) : ?>
                                        </span>
                                    </label>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </span></div>
                    <div class="yatoon-manage-row"><span class="ymr-label"><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?></span><span class="ymr-value"><?php echo esc_html( $start_dt->format( 'F j, Y' ) ); ?></span></div>
                    <div class="yatoon-manage-row"><span class="ymr-label"><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></span><span class="ymr-value"><?php echo esc_html( $start_dt->format( 'g:i A' ) . ' - ' . $end_dt->format( 'g:i A' ) ); ?></span></div>
                    <div class="yatoon-manage-row"><span class="ymr-label"><?php esc_html_e( 'Name', 'yatoon-booking-system' ); ?></span><span class="ymr-value"><?php echo esc_html( $booking->customer_name ); ?></span></div>
                    <div class="yatoon-manage-row"><span class="ymr-label"><?php esc_html_e( 'Status', 'yatoon-booking-system' ); ?></span><span id="yatoon-manage-status" class="ymr-value yatoon-status-<?php echo esc_attr( strtolower( $display_status ) ); ?>"><?php echo esc_html( ucfirst( str_replace( '_', ' ', $display_status ) ) ); ?></span></div>
                </div>

                <?php if ( $is_cancelled ) : ?>
                    <div class="yatoon-manage-notice yatoon-notice-info">
                        <?php esc_html_e( 'This appointment has been cancelled.', 'yatoon-booking-system' ); ?>
                        <?php if ( $business_phone ) : ?>
                            <?php echo esc_html__( 'To book again, call us at ', 'yatoon-booking-system' ) . '<a href="tel:' . esc_attr( $business_phone ) . '">' . esc_html( $business_phone ) . '</a>'; ?>
                        <?php endif; ?>
                    </div>
                <?php elseif ( $is_past ) : ?>
                    <div class="yatoon-manage-notice yatoon-notice-info">
                        <?php esc_html_e( 'This appointment has already passed.', 'yatoon-booking-system' ); ?>
                    </div>
                <?php elseif ( $external_locked ) : ?>
                    <div class="yatoon-manage-notice yatoon-notice-info">
                        <?php esc_html_e( 'This appointment is managed by our booking system and cannot be changed online. Please contact us to reschedule or cancel.', 'yatoon-booking-system' ); ?>
                        <?php if ( $business_phone ) { echo ' <a href="tel:' . esc_attr( $business_phone ) . '">' . esc_html( $business_phone ) . '</a>';} ?>
                    </div>
                <?php elseif ( ! $can_cancel && $min_hours > 0 ) : ?>
                    <div class="yatoon-manage-notice yatoon-notice-warning">
                        <?php /* translators: %s: Minimum notice in hours. */ printf( esc_html__( 'Changes must be made at least %s hour(s) before your appointment. Please call us directly.', 'yatoon-booking-system' ), esc_html( (string) $min_hours ) ); ?>
                        <?php if ( $business_phone ) { echo ' <a href="tel:' . esc_attr( $business_phone ) . '">' . esc_html( $business_phone ) . '</a>';} ?>
                    </div>
                <?php else : ?>

                    <div class="yatoon-manage-actions" id="yatoon-manage-actions">
                        <?php if ( $can_reschedule ) : ?>
                            <button type="button" class="yatoon-btn yatoon-btn-primary" id="yatoon-reschedule-btn">
                                <?php esc_html_e( 'Reschedule', 'yatoon-booking-system' ); ?>
                            </button>
                        <?php endif; ?>
                        <?php if ( $can_change_services ) : ?>
                            <button type="button" class="yatoon-btn yatoon-btn-outline" id="yatoon-change-services-btn" aria-expanded="false" aria-controls="yatoon-change-services-panel">
                                <?php esc_html_e( 'Change Services', 'yatoon-booking-system' ); ?>
                            </button>
                        <?php endif; ?>
                        <?php if ( $can_cancel ) : ?>
                            <button type="button" class="yatoon-btn yatoon-btn-outline" id="yatoon-cancel-btn">
                                <?php echo esc_html( $can_pick_cancel ? __( 'Cancel Selected Items', 'yatoon-booking-system' ) : __( 'Cancel Appointment', 'yatoon-booking-system' ) ); ?>
                            </button>
                        <?php endif; ?>
                    </div>

                    <?php if ( $can_change_services ) : ?>
                    <div id="yatoon-change-services-panel" style="display:none;" class="yatoon-reschedule-panel yatoon-change-services-panel" aria-labelledby="yatoon-change-services-heading">
                        <h3 id="yatoon-change-services-heading"><?php esc_html_e( 'Change Services', 'yatoon-booking-system' ); ?></h3>
                        <p class="yatoon-change-services-help"><?php esc_html_e( 'Choose replacement services for this appointment. Changes take effect only after Save Services succeeds. To remove a service, use Cancel Selected Items.', 'yatoon-booking-system' ); ?></p>
                        <div id="yatoon-change-services-list"></div>
                        <div id="yatoon-change-services-status" class="yatoon-change-services-status" role="status" aria-live="polite" style="display:none;"></div>
                        <button type="button" class="yatoon-btn yatoon-btn-outline yatoon-btn-sm" id="yatoon-retry-service-staff-btn" style="display:none;"><?php esc_html_e( 'Check availability again', 'yatoon-booking-system' ); ?></button>
                        <button type="button" class="yatoon-btn yatoon-btn-outline yatoon-btn-sm" id="yatoon-reload-appointment-btn" style="display:none;"><?php esc_html_e( 'Refresh appointment', 'yatoon-booking-system' ); ?></button>
                        <div class="yatoon-reschedule-confirm-row">
                            <button type="button" class="yatoon-btn yatoon-btn-outline yatoon-btn-sm" id="yatoon-add-service-row-btn" disabled><?php esc_html_e( 'Add Service', 'yatoon-booking-system' ); ?></button>
                            <button type="button" class="yatoon-btn yatoon-btn-primary" id="yatoon-save-services-btn" disabled><?php esc_html_e( 'Save Services', 'yatoon-booking-system' ); ?></button>
                            <button type="button" class="yatoon-btn yatoon-btn-ghost" id="yatoon-cancel-services-btn"><?php esc_html_e( 'Back Without Saving', 'yatoon-booking-system' ); ?></button>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Reschedule panel (hidden by default) -->
                    <?php if ( $can_reschedule ) : ?>
                    <div id="yatoon-reschedule-panel" style="display:none;" class="yatoon-reschedule-panel">
                        <h3><?php esc_html_e( 'Choose a New Date & Time', 'yatoon-booking-system' ); ?></h3>
                        <div class="yatoon-reschedule-date-row">
                            <label for="yatoon-reschedule-date"><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?></label>
                            <input type="date" id="yatoon-reschedule-date"
                                   value="<?php echo esc_attr( $default_reschedule_dt->format( 'Y-m-d' ) ); ?>"
                                   min="<?php echo esc_attr( $min_reschedule_dt->format( 'Y-m-d' ) ); ?>"
                                   max="<?php echo esc_attr( $max_reschedule_dt->format( 'Y-m-d' ) ); ?>">
                            <button type="button" class="yatoon-btn yatoon-btn-sm" id="yatoon-load-slots-btn">
                                <?php esc_html_e( 'Show Available Times', 'yatoon-booking-system' ); ?>
                            </button>
                        </div>
                        <div id="yatoon-slots-wrap" style="display:none;">
                            <div id="yatoon-slots-list" class="yatoon-slots-list"></div>
                            <div class="yatoon-reschedule-confirm-row" id="yatoon-reschedule-confirm-row" style="display:none;">
                                <button type="button" class="yatoon-btn yatoon-btn-primary" id="yatoon-confirm-reschedule-btn">
                                    <?php esc_html_e( 'Confirm Reschedule', 'yatoon-booking-system' ); ?>
                                </button>
                            </div>
                        </div>
                        <div id="yatoon-slots-msg" class="yatoon-manage-notice" style="display:none;"></div>
                        <div class="yatoon-reschedule-confirm-row">
                            <button type="button" class="yatoon-btn yatoon-btn-ghost" id="yatoon-cancel-reschedule-btn">
                                ← <?php esc_html_e( 'Back to appointment', 'yatoon-booking-system' ); ?>
                            </button>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div id="yatoon-manage-msg" class="yatoon-manage-notice" role="status" aria-live="polite" style="display:none;"></div>

                <?php endif; ?>

                <div class="yatoon-manage-footer">
                    <?php $portal_url = class_exists( 'YATOON_Customer_Portal' ) ? YATOON_Customer_Portal::portal_url() : get_option( 'yatoon_portal_url', '' ); ?>
                    <?php if ( $portal_url ) : ?>
                        <p><a class="yatoon-btn yatoon-btn-ghost yatoon-manage-return" href="<?php echo esc_url( $portal_url ); ?>">← <?php esc_html_e( 'Back to My Appointments', 'yatoon-booking-system' ); ?></a></p>
                    <?php endif; ?>
                    <?php if ( $business_phone ) : ?>
                        <p><?php esc_html_e( 'Need help? Call us:', 'yatoon-booking-system' ); ?> <a href="tel:<?php echo esc_attr( $business_phone ); ?>"><?php echo esc_html( $business_phone ); ?></a></p>
                    <?php endif; ?>
                </div>

            </div>

        </div>
        <?php
        return ob_get_clean();
    }
}
