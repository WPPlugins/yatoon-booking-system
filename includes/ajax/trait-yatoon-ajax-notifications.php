<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
/**
 * Customer and admin booking notifications (email composition).
 *
 * Extracted from class-yatoon-ajax.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Ajax_Notifications {

    /**
     * Build the customer-facing service composition used by emails.
     * Multi-service bookings keep their option IDs per segment so variations
     * and add-ons (for example "Fill-in + Standard Nail Art") are not lost.
     */
    private function notification_service_details( $booking, $fallback_service ) {
        global $wpdb;

        $entries = ! empty( $booking['services_info'] ) && is_array( $booking['services_info'] )
            ? $booking['services_info']
            : array( array(
                'service'    => $fallback_service,
                'start_time' => $booking['start_time'] ?? '',
                'end_time'   => $booking['end_time'] ?? '',
                'option_ids' => $booking['selected_options'] ?? array(),
            ) );

        // Whose service is whose. A visit booked for two people came out as a
        // flat list in which the same service for two different people even
        // collapsed into one line, because the list was de-duplicated. The
        // label is only shown when there is more than one person in the visit.
        $guests_in_visit = array();
        foreach ( $entries as $entry ) {
            $entry_guest = trim( (string) ( $entry['guest_label'] ?? '' ) );
            $guests_in_visit[ ( '' === $entry_guest || 'Me' === $entry_guest ) ? 'Me' : $entry_guest ] = true;
        }
        $name_the_guest = count( $guests_in_visit ) > 1;

        // Same reasoning for the professional: a visit split across two of them
        // was announced under a single "Staff:" heading naming only the first.
        $staff_in_visit = array();
        foreach ( $entries as $entry ) {
            $entry_staff = isset( $entry['staff'] ) && is_object( $entry['staff'] ) ? (string) ( $entry['staff']->name ?? '' ) : '';
            if ( '' !== $entry_staff ) {
                $staff_in_visit[ $entry_staff ] = true;
            }
        }
        $name_the_staff = count( $staff_in_visit ) > 1;

        $lines = array();
        $all_option_names = array();
        foreach ( $entries as $entry ) {
            $entry_service = $entry['service'] ?? $fallback_service;
            $service_name  = is_object( $entry_service ) && ! empty( $entry_service->name )
                ? $entry_service->name
                : __( 'Service', 'yatoon-booking-system' );
            $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $entry['option_ids'] ?? array() ) ) ) ) );
            $names = array();

            if ( $ids ) {
                $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $rows = yatoon_db_get_results( $wpdb->prepare(
                    "SELECT id, name FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ($placeholders)",
                    ...$ids
                ) );
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $names_by_id = array();
                foreach ( (array) $rows as $row ) {
                    $names_by_id[ (int) $row->id ] = $row->name;
                }
                foreach ( $ids as $id ) {
                    if ( ! empty( $names_by_id[ $id ] ) ) {
                        $names[] = $names_by_id[ $id ];
                        $all_option_names[] = $names_by_id[ $id ];
                    }
                }
            }

            $line = $service_name;
            if ( $names ) {
                $line .= ' - ' . implode( ' + ', array_values( array_unique( $names ) ) );
            }
            $segment_duration = yatoon_effective_booking_duration_minutes( $entry, $entry_service );
            if ( $segment_duration > 0 ) {
                $line .= ' (' . $segment_duration . ' min)';
            }
            if ( $name_the_staff ) {
                $entry_staff = isset( $entry['staff'] ) && is_object( $entry['staff'] ) ? (string) ( $entry['staff']->name ?? '' ) : '';
                if ( '' !== $entry_staff ) {
                    $line .= ' - ' . $entry_staff;
                }
            }
            if ( $name_the_guest ) {
                $entry_guest = trim( (string) ( $entry['guest_label'] ?? '' ) );
                $entry_guest = ( '' === $entry_guest || 'Me' === $entry_guest )
                    ? __( 'You', 'yatoon-booking-system' )
                    : $entry_guest;
                $line = $entry_guest . ': ' . $line;
            }
            $lines[] = $line;
        }

        // Only de-duplicate when nobody is named: two people really can book the
        // same service, and collapsing those is how a two-person visit lost a
        // line in the confirmation.
        $unique_lines = $name_the_guest ? $lines : array_values( array_unique( $lines ) );

        return array(
            'lines'        => $unique_lines,
            'service_name' => implode( '; ', $unique_lines ),
            'option_names' => implode( ', ', array_values( array_unique( $all_option_names ) ) ),
        );
    }

    /**
     * How long the whole visit runs, wall clock.
     *
     * One segment's length is not the visit's: services for one person run back
     * to back and different people run in parallel, so a three-service booking
     * for two people was being announced as "50 min" because that happened to
     * be the length of the row the combined booking was built from.
     */
    private function notification_visit_duration_minutes( $booking, $fallback_service ) {
        $entries = ! empty( $booking['services_info'] ) && is_array( $booking['services_info'] )
            ? $booking['services_info']
            : array();
        $earliest = null;
        $latest   = null;
        foreach ( $entries as $entry ) {
            $entry_start = ! empty( $entry['start_time'] ) ? strtotime( (string) $entry['start_time'] ) : false;
            $entry_end   = ! empty( $entry['end_time'] ) ? strtotime( (string) $entry['end_time'] ) : false;
            if ( $entry_start && ( null === $earliest || $entry_start < $earliest ) ) {
                $earliest = $entry_start;
            }
            if ( $entry_end && ( null === $latest || $entry_end > $latest ) ) {
                $latest = $entry_end;
            }
        }
        if ( null !== $earliest && null !== $latest && $latest > $earliest ) {
            return (int) round( ( $latest - $earliest ) / 60 );
        }
        return yatoon_effective_booking_duration_minutes( $booking, $fallback_service );
    }

    /**
     * Email the business owner about a new booking
     */
    private function notify_admin_new_booking( $booking, $service, $staff ) {
        $admin_email = get_option('yatoon_contact_email', '');
        if (empty($admin_email)) { return;
        }

        $business_name = get_option('yatoon_business_name', 'Your Business');
        $start         = new DateTime($booking['start_time']);
        $duration      = $this->notification_visit_duration_minutes( $booking, $service );
        $details       = $this->notification_service_details( $booking, $service );
        $subject       = 'New Booking: ' . $service->name . ' - ' . $start->format('M j, Y g:i A');

        $body  = 'New booking received!

';
        $body .= "Customer:  {$booking['customer_name']}
";
        $body .= "Email:     {$booking['customer_email']}
";
        $body .= "Phone:     {$booking['customer_phone']}
";
        $body .= "Services:\n";
        foreach ( $details['lines'] as $service_line ) {
            $body .= "  - {$service_line}\n";
        }
        $body .= "Staff:     {$staff->name}
";
        $body .= 'Date/Time: ' . $start->format('l, F j, Y') . ' at ' . $start->format('g:i A') . '
';
        $body .= "Duration:  {$duration} min
";
        $body .= "Price:     \${$booking['total_price']}
";
        if (!empty($booking['notes'])) {
            $body .= "Notes:     {$booking['notes']}
";
        }
        if (!empty($booking['design_image_url'])) {
            $body .= "Design reference: {$booking['design_image_url']}
";
        }
        $body .= '
View in admin: ' . admin_url('admin.php?page=sbs-bookings') . '
';
        $body .= "
  - {$business_name} Booking System";

        $this->send_tracked_notification_email( $admin_email, $subject, $body );
    }

    /**
     * Keep booking confirmation/admin notification delivery observable without
     * changing when those notifications are triggered.
     */
    private function send_tracked_notification_email( $to, $subject, $body, $headers = array() ) {
        if ( class_exists( 'YATOON_Notifications' ) ) {
            return YATOON_Notifications::send_tracked_mail( $to, $subject, $body, $headers );
        }
        return wp_mail( $to, $subject, $body, $headers );
    }

        /**
     * Send confirmation email
     */
    private function send_confirmation_email( $booking, $service, $staff ) {
        $to = $booking['customer_email'];

        // Get custom subject
        $subject = get_option('yatoon_email_subject', 'Booking Confirmation - {service_name}');

        $start_time = new DateTime($booking['start_time']);
        $end_time   = new DateTime($booking['end_time']);
        $duration_minutes = $this->notification_visit_duration_minutes( $booking, $service );

        // Extract staff first name
        $staff_name       = $staff ? $staff->name : 'Your stylist';
        $staff_first_name = $this->get_first_name($staff_name);
        $business_name    = get_option('yatoon_business_name', get_bloginfo('name'));
        $business_phone   = get_option('yatoon_business_phone', get_option('yatoon_contact_phone', ''));
        $business_address = get_option('yatoon_business_address', get_option('sbs_business_address', ''));
        $business_website = get_option('yatoon_business_website', get_option('sbs_business_website', home_url('/')));
        if ( empty( $business_website ) ) { $business_website = home_url('/'); }
        $business_email   = get_option('yatoon_contact_email', '');
        $primary_color    = get_option('yatoon_primary_color', '#ec4899');
        $service_details  = $this->notification_service_details( $booking, $service );

        // Choose email template style
        $template_style = get_option('yatoon_email_template_style', 'plain'); // plain | modern | minimal | branded

        // Get custom template
        $template = get_option('yatoon_email_template',
'Dear {customer_name},

Your booking has been confirmed.

Service:    {service_name}
Option:     {option_names}
Staff:      {staff_name}
Date:       {date}
Time:       {time}
Duration:   {duration} minutes
Price:      ${total_price}

Payment: Please pay at the salon after your service. Thank you.

Notes: {notes}

Need to reschedule or cancel?
Use your self-service link (valid 7 days):
{manage_link}

Add this appointment to your calendar:
{calendar_link}

Thank you for choosing {business_name}.
We look forward to seeing you.

Salon details:
{business_address}
Phone: {business_phone}
Website: {business_website}

Best regards,
{business_name}');

        // Collect option names
        global $wpdb;
        $option_names = $service_details['option_names'];
        if ( empty( $option_names ) && !empty($booking['selected_options'])) {
            $ids = array_map('intval', (array) $booking['selected_options']);
            if ($ids) {
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $opts = yatoon_db_get_col($wpdb->prepare(
                    "SELECT name FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ($placeholders)",
                    ...$ids
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $option_names = implode(', ', $opts);
            }
        }
        if (empty($option_names)) { $option_names = '-';
        }

        // Replace all variables
        $variables = array(
            '{customer_name}',
            '{customer_first_name}',
            '{customer_email}',
            '{customer_phone}',
            '{service_name}',
            '{option_names}',
            '{staff_name}',
            '{staff_first_name}',
            '{date_time}',
            '{date}',
            '{time}',
            '{duration}',
            '{end_time}',
            '{total_price}',
            '{notes}',
            '{business_name}',
            '{business_phone}',
            '{business_address}',
            '{business_website}',
            '{business_email}',
            '{manage_link}',
            '{calendar_link}',
        );
        $name_parts = explode(' ', $booking['customer_name'], 2);

        // Build manage-booking link.
        // Local Only: include our self-service URL.
        // Square / Vagaro: those platforms send their own confirmation emails with
        // built-in cancel/reschedule links, so we show a note instead so customers
        // are not confused by two conflicting sets of links.
        // Generate manage link for all platforms (local, Square, Vagaro)
        $manage_link_text = '';
        if ( ! empty( $booking['manage_token'] ) && class_exists( 'Yatoon_Manage_Booking' ) ) {
            $manage_link_text = Yatoon_Manage_Booking::get_manage_url( $booking['manage_token'] );
        }
        $calendar_link_text = '';
        if ( ! empty( $booking['booking_id'] ) && ! empty( $booking['manage_token'] ) ) {
            $calendar_link_text = YATOON_Calendar_Links::get_calendar_url( $booking['booking_id'], $booking['manage_token'] );
        }

        $replacements = array(
            $booking['customer_name'],
            $name_parts[0],
            $booking['customer_email'],
            $booking['customer_phone'],
            $service_details['service_name'],
            $option_names,
            $staff_name,
            $staff_first_name,
            $start_time->format('F j, Y g:i A'),
            $start_time->format('F j, Y'),
            $start_time->format('g:i A'),
            $duration_minutes,
            $end_time->format('g:i A'),
            // 4.6.3: "+" when the visit includes an option priced by design, so
            // the email agrees with the "$45.00+" the booking form showed.
            number_format($booking['total_price'], 2)
                . ( function_exists( 'yatoon_price_varies_suffix' )
                    ? yatoon_price_varies_suffix( array(
                        'option_names'     => $option_names,
                        'booking_id'       => $booking['booking_id'] ?? 0,
                        'selected_options' => $booking['selected_options'] ?? array(),
                    ) )
                    : '' ),
            $booking['notes'] ?: '-',
            $business_name,
            $business_phone ?: '-',
            $business_address ?: '-',
            $business_website,
            $business_email,
            $manage_link_text,
            $calendar_link_text ?: '-',
        );

        // Subject replacement
        $subject = str_replace($variables, $replacements, $subject);
        $message_body = str_replace($variables, $replacements, $template);
        if ( (float) ( $booking['gift_card_amount'] ?? 0 ) > 0 ) {
            $message_body .= "\n" . sprintf( __( 'Gift card payment: -%1$s. Remaining amount due: %2$s.', 'yatoon-booking-system' ), YATOON_Tax::format_money( $booking['gift_card_amount'] ), YATOON_Tax::format_money( $booking['amount_due'] ?? YATOON_Gift_Cards::amount_due( $booking ) ) );
        }

        // Keep self-service links visible even when an older custom email template is still saved.
        $supplemental_lines = array();
        if ( $business_address && strpos( $template, '{business_address}' ) === false ) {
            $supplemental_lines[] = 'Address: ' . $business_address;
        }
        if ( $business_phone && strpos( $template, '{business_phone}' ) === false ) {
            $supplemental_lines[] = 'Phone: ' . $business_phone;
        }
        if ( $business_website && strpos( $template, '{business_website}' ) === false ) {
            $supplemental_lines[] = 'Website: ' . $business_website;
        }
        if ( $manage_link_text && strpos( $template, '{manage_link}' ) === false ) {
            $supplemental_lines[] = 'Manage, reschedule, or cancel: ' . $manage_link_text;
        }
        if ( $calendar_link_text && strpos( $template, '{calendar_link}' ) === false ) {
            $supplemental_lines[] = 'Add to calendar: ' . $calendar_link_text;
        }
        // WhatsApp link
        if (get_option('yatoon_whatsapp_enabled', '0') === '1') {
            $wa_number = preg_replace('/[^0-9]/', '', get_option('yatoon_whatsapp_number', get_option('yatoon_business_phone', '')));
        $wa_prefill = get_option('yatoon_whatsapp_prefill', __( 'Hi! I just booked an appointment.', 'yatoon-booking-system' ));
            if ($wa_number) {
                $supplemental_lines[] = 'Message us on WhatsApp: https://wa.me/' . $wa_number . '?text=' . rawurlencode($wa_prefill);
            }
        }
        if ( ! empty( $supplemental_lines ) ) {
            $message_body .= "\n\nSalon and appointment links:\n" . implode("\n", $supplemental_lines);
        }

        // Wrap in HTML template if style is not plain
        if ($template_style !== 'plain') {
            $message_body = $this->wrap_email_html($message_body, $template_style, $primary_color, $business_name);
            $headers = array('Content-Type: text/html; charset=UTF-8');
        } else {
            $headers = array();
        }

        $this->send_tracked_notification_email( $to, $subject, $message_body, $headers );

        // Also notify admin if enabled
        if (get_option('yatoon_email_notify_admin', '0') === '1') {
            $admin_subject = '[New Booking] ' . $booking['customer_name'] . ' - ' . $service->name . ' on ' . $start_time->format('M j, Y g:i A');
            $admin_body = "New booking received!\n\n"
                . 'Customer: ' . $booking['customer_name'] . "\n"
                . 'Email: ' . $booking['customer_email'] . "\n"
                . 'Phone: ' . $booking['customer_phone'] . "\n"
                . 'Services: ' . $service_details['service_name'] . "\n"
                . 'Option: ' . $option_names . "\n"
                . 'Staff: ' . $staff_name . "\n"
                . 'Date/Time: ' . $start_time->format('F j, Y g:i A') . "\n"
                . 'Price: $' . number_format($booking['total_price'], 2) . "\n"
                . 'Notes: ' . ( $booking['notes'] ?: '-' ) . "\n";
            $this->send_tracked_notification_email( $business_email, $admin_subject, $admin_body );
        }
    }

    /**
     * Wrap plain-text email body in an HTML email template
     */
    private function wrap_email_html( $body_text, $style, $primary_color, $business_name ) {
        // Convert plain text to simple HTML paragraphs
        $html_body = nl2br(esc_html($body_text));

        if ($style === 'modern') {
            return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:0;background:#f4f4f5;font-family:\'Helvetica Neue\',Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:40px 16px;">
  <tr><td align="center">
    <table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.08);">
      <tr><td style="background:' . esc_attr($primary_color) . ';padding:32px 40px;text-align:center;">
        ' . ( get_option('yatoon_business_logo') ? '<img src="' . esc_url(get_option('yatoon_business_logo')) . '" alt="' . esc_attr($business_name) . '" style="height:60px;max-width:200px;object-fit:contain;display:block;margin:0 auto 16px;" />' : '' ) . '
        <h1 style="color:#fff;margin:0;font-size:28px;font-weight:700;">' . esc_html($business_name) . '</h1>
          <p style="color:rgba(255,255,255,.85);margin:8px 0 0;font-size:16px;">Booking Confirmed</p>
      </td></tr>
      <tr><td style="padding:40px;color:#374151;font-size:15px;line-height:1.7;">' . $html_body . '</td></tr>
      <tr><td style="background:#f9fafb;padding:24px 40px;text-align:center;border-top:1px solid #e5e7eb;">
        ' . ( YATOON_License::is_pro() ? '' : '<p style="margin:0;color:#9ca3af;font-size:13px;">Powered by Yatoon Booking System</p>' ) . '
      </td></tr>
    </table>
  </td></tr>
</table></body></html>';
        } elseif ($style === 'minimal') {
            return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="margin:0;padding:40px 16px;background:#fff;font-family:Georgia,serif;color:#1f2937;max-width:560px;margin:auto;">
' . ( get_option('yatoon_business_logo') ? '<img src="' . esc_url(get_option('yatoon_business_logo')) . '" alt="' . esc_attr($business_name) . '" style="height:50px;max-width:180px;object-fit:contain;display:block;margin:0 auto 16px;" />' : '<h2 style="color:' . esc_attr($primary_color) . ';border-bottom:2px solid ' . esc_attr($primary_color) . ';padding-bottom:12px;">' . esc_html($business_name) . '</h2>' ) . '
<div style="line-height:1.8;font-size:15px;">' . $html_body . '</div>
<p style="margin-top:40px;font-size:12px;color:#9ca3af;border-top:1px solid #e5e7eb;padding-top:16px;">Yatoon Booking System</p>
</body></html>';
        } elseif ($style === 'branded') {
            return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:0;background:#1f2937;font-family:\'Helvetica Neue\',Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#1f2937;padding:40px 16px;">
  <tr><td align="center">
    <table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#111827;border-radius:16px;overflow:hidden;">
      <tr><td style="padding:40px;text-align:center;border-bottom:1px solid #374151;">
        ' . ( get_option('yatoon_business_logo') ? '<img src="' . esc_url(get_option('yatoon_business_logo')) . '" alt="' . esc_attr($business_name) . '" style="height:56px;max-width:180px;object-fit:contain;display:block;margin:0 auto 12px;filter:brightness(0) invert(1);" />' : '' ) . '
        <div style="display:inline-block;width:8px;height:8px;border-radius:50%;background:' . esc_attr($primary_color) . ';margin-right:8px;"></div>
        <span style="color:#fff;font-size:22px;font-weight:700;">' . esc_html($business_name) . '</span>
      </td></tr>
      <tr><td style="padding:40px;color:#d1d5db;font-size:15px;line-height:1.8;">' . $html_body . '</td></tr>
      <tr><td style="padding:24px 40px;text-align:center;border-top:1px solid #374151;">
        <p style="margin:0;color:#4b5563;font-size:12px;">Yatoon Booking System</p>
      </td></tr>
    </table>
  </td></tr>
</table></body></html>';
        }

        // Fallback - plain text
        return $body_text;
    }

    /**
     * Extract first name
     */
    private function get_first_name( $full_name ) {
        if (empty($full_name)) {
            return '';
        }
        // Extract first word
        $parts = preg_split('/\s+/', trim($full_name));
        return $parts[0];
    }
}
