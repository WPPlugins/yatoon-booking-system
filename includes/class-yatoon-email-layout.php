<?php
/**
 * Shared presentation for customer booking emails.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Email_Layout {
    /**
     * Render the confirmation email while preserving merchant wording.
     *
     * @param string $body_text     Resolved template text.
     * @param string $style         plain, modern, minimal, or branded.
     * @param string $primary_color Saved brand color.
     * @param string $business_name Business display name.
     * @return string
     */
    public static function confirmation( $body_text, $style, $primary_color, $business_name ) {
        return self::render( $body_text, $style, $primary_color, $business_name, __( 'Booking confirmed', 'yatoon-booking-system' ), true );
    }

    /** Render a customer notification with a logo, readable card, and linked actions. */
    public static function render( $body_text, $style, $primary_color, $business_name, $heading = '', $is_confirmation = false ) {
        if ( 'plain' === $style ) {
            return (string) $body_text;
        }

        $style = in_array( $style, array( 'modern', 'minimal', 'branded' ), true ) ? $style : 'modern';
        $accent = sanitize_hex_color( $primary_color ) ?: '#ec4899';
        $business_name = (string) $business_name;
        $logo_source = (string) get_option( 'yatoon_business_logo', '' );
        if ( ! $logo_source && function_exists( 'wp_get_attachment_image_url' ) ) {
            $logo_source = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'full' );
        }
        $logo_url = esc_url( $logo_source );
        $logo = $logo_url
            ? '<img src="' . $logo_url . '" alt="' . esc_attr( $business_name ) . '" width="160" style="display:block;max-width:160px;max-height:64px;width:auto;height:auto;margin:0 auto 14px;" />'
            : '';
        $is_dark = 'branded' === $style;
        $is_minimal = 'minimal' === $style;
        $outer = $is_dark ? '#101827' : ( $is_minimal ? '#ffffff' : '#f4f5f8' );
        $surface = $is_dark ? '#172033' : '#ffffff';
        $heading_color = $is_dark ? '#ffffff' : '#111827';
        $body_color = $is_dark ? '#e5e7eb' : '#344054';
        $muted = $is_dark ? '#b6c0d0' : '#667085';
        $line = $is_dark ? '#354052' : '#e4e7ec';
        $font = $is_minimal ? 'Georgia,serif' : 'Arial,Helvetica,sans-serif';
        $powered_by = class_exists( 'YATOON_License' ) && YATOON_License::is_pro()
            ? ''
            : '<p style="margin:18px 0 0;color:' . $muted . ';font-size:11px;text-align:center;">' . esc_html__( 'Powered by Yatoon Booking', 'yatoon-booking-system' ) . '</p>';
        $content = self::render_body( (string) $body_text, $accent, $body_color, $muted, $is_confirmation );
        $heading = $heading ? $heading : __( 'Appointment update', 'yatoon-booking-system' );

        return '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:0;background:' . $outer . ';font-family:' . $font . ';">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:' . $outer . ';"><tr><td align="center" style="padding:28px 12px;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;border:1px solid ' . $line . ';border-radius:16px;background:' . $surface . ';">'
            . '<tr><td align="center" style="padding:28px 24px 20px;border-bottom:3px solid ' . esc_attr( $accent ) . ';">'
            . $logo
            . '<p style="margin:0;color:' . $muted . ';font-size:13px;font-weight:700;letter-spacing:.04em;">' . esc_html( $business_name ) . '</p>'
            . '<h1 style="margin:14px 0 0;color:' . $heading_color . ';font-size:27px;line-height:1.25;">' . esc_html( $heading ) . '</h1>'
            . '</td></tr><tr><td style="padding:24px 26px 28px;color:' . $body_color . ';font-size:16px;line-height:1.65;overflow-wrap:anywhere;">'
            . $content . $powered_by
            . '</td></tr></table></td></tr></table></body></html>';
    }

    /**
     * A short branded notice: logo, business name, heading, one message, an optional
     * button, the business contact details and a footer (for example an unsubscribe link).
     *
     * @param string $heading     Heading under the logo.
     * @param string $message     Plain message text.
     * @param array  $action      Optional array( 'label' => ..., 'url' => ... ).
     * @param array  $contact     Optional list of array( 'text' => ..., 'href' => ... ) lines.
     * @param string $footer_html Small print under the card; the caller escapes it.
     * @param string $style       modern, minimal or branded.
     * @return string
     */
    public static function notice( $heading, $message, $action = array(), $contact = array(), $footer_html = '', $style = 'modern' ) {
        $style  = in_array( $style, array( 'modern', 'minimal', 'branded' ), true ) ? $style : 'modern';
        $accent = sanitize_hex_color( (string) get_option( 'yatoon_primary_color', '' ) ) ?: '#ec4899';
        $name   = wp_specialchars_decode( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ), ENT_QUOTES );
        $logo_source = (string) get_option( 'yatoon_business_logo', '' );
        if ( ! $logo_source && function_exists( 'wp_get_attachment_image_url' ) ) {
            $logo_source = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'full' );
        }
        $logo = $logo_source
            ? '<img src="' . esc_url( $logo_source ) . '" alt="' . esc_attr( $name ) . '" width="160" style="display:block;max-width:160px;max-height:64px;width:auto;height:auto;margin:0 auto 14px;" />'
            : '';
        $dark    = 'branded' === $style;
        $minimal = 'minimal' === $style;
        $outer   = $dark ? '#101827' : ( $minimal ? '#ffffff' : '#f4f5f8' );
        $surface = $dark ? '#172033' : '#ffffff';
        $head_c  = $dark ? '#ffffff' : '#111827';
        $body_c  = $dark ? '#e5e7eb' : '#344054';
        $muted   = $dark ? '#b6c0d0' : '#667085';
        $line    = $dark ? '#354052' : '#e4e7ec';
        $font    = $minimal ? 'Georgia,serif' : 'Arial,Helvetica,sans-serif';

        $button = '';
        if ( ! empty( $action['url'] ) && ! empty( $action['label'] ) ) {
            $button = '<p style="margin:22px 0 0;text-align:center;"><a href="' . esc_url( $action['url'] ) . '" style="display:inline-block;background:' . esc_attr( $accent ) . ';color:#ffffff;text-decoration:none;font-weight:700;font-size:16px;padding:13px 26px;border-radius:10px;">' . esc_html( $action['label'] ) . '</a></p>';
        }
        $details = '';
        foreach ( (array) $contact as $row ) {
            if ( empty( $row['text'] ) ) {
                continue;
            }
            $text     = esc_html( $row['text'] );
            $details .= '<div style="margin:2px 0;">' . ( ! empty( $row['href'] ) ? '<a href="' . esc_url( $row['href'] ) . '" style="color:' . esc_attr( $body_c ) . ';text-decoration:none;">' . $text . '</a>' : $text ) . '</div>';
        }
        $contact_html = '' === $details ? '' : '<div style="margin-top:24px;padding-top:16px;border-top:1px solid ' . $line . ';color:' . $muted . ';font-size:14px;line-height:1.6;text-align:center;"><strong style="color:' . $head_c . ';">' . esc_html( $name ) . '</strong>' . $details . '</div>';
        $powered = class_exists( 'YATOON_License' ) && YATOON_License::is_pro()
            ? ''
            : '<p style="margin:10px 0 0;color:' . $muted . ';font-size:11px;text-align:center;">' . esc_html__( 'Powered by Yatoon Booking', 'yatoon-booking-system' ) . '</p>';
        $small = '' === $footer_html ? '' : '<p style="margin:16px 0 0;color:' . $muted . ';font-size:12px;line-height:1.5;text-align:center;">' . $footer_html . '</p>';

        return '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:0;background:' . $outer . ';font-family:' . $font . ';">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:' . $outer . ';"><tr><td align="center" style="padding:28px 12px;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;border:1px solid ' . $line . ';border-radius:16px;background:' . $surface . ';">'
            . '<tr><td align="center" style="padding:28px 24px 20px;border-bottom:3px solid ' . esc_attr( $accent ) . ';">' . $logo
            . '<p style="margin:0;color:' . $muted . ';font-size:13px;font-weight:700;letter-spacing:.04em;">' . esc_html( $name ) . '</p>'
            . '<h1 style="margin:14px 0 0;color:' . $head_c . ';font-size:26px;line-height:1.25;">' . esc_html( $heading ) . '</h1></td></tr>'
            . '<tr><td style="padding:24px 26px 28px;color:' . $body_c . ';font-size:16px;line-height:1.65;overflow-wrap:anywhere;">'
            . '<p style="margin:0;">' . esc_html( $message ) . '</p>' . $button . $contact_html . '</td></tr></table>'
            . $small . $powered . '</td></tr></table></body></html>';
    }

    /** Resolve the configured public booking page, with a safe home-page fallback. */
    public static function booking_url( $service_id = 0 ) {
        $url = get_option( 'yatoon_book_new_url', '' );
        $page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
        if ( ! $url && $page_id && 'publish' === get_post_status( $page_id ) ) {
            $url = get_permalink( $page_id );
        }
        if ( ! $url ) {
            $url = get_option( 'yatoon_booking_page_url', '' );
        }
        if ( ! $url ) {
            $url = home_url( '/' );
        }
        if ( $service_id ) {
            $url = add_query_arg( 'yatoon_service', absint( $service_id ), $url );
        }
        return esc_url_raw( $url );
    }

    /** Render details, contact links, map links, and one tidy group of actions. */
    private static function render_body( $body_text, $accent, $body_color, $muted, $is_confirmation = false ) {
        $lines = preg_split( '/\r\n|\r|\n/', trim( $body_text ) );
        $html = '';
        $details = array();
        $actions = array();
        $locations = array();
        $salon_links = array();
        $closing = array();
        $pending_action = '';
        $in_closing = false;

        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                $html .= self::render_detail_table( $details, $body_color, $muted );
                $details = array();
                continue;
            }

            if ( $in_closing && preg_match( '/^Salon and appointment links:?$/i', $line ) ) {
                $in_closing = false;
            }
            if ( preg_match( '/^Thank you for choosing\b/i', $line ) || preg_match( '/^We look forward to seeing you\b/i', $line ) || preg_match( '/^(Best regards|Kind regards|Sincerely|Warm regards),?$/i', $line ) ) {
                $in_closing = true;
            }
            if ( $in_closing ) {
                $closing[] = $line;
                continue;
            }

            if ( preg_match( '/^-{3,}$/', $line ) ) {
                $html .= self::render_detail_table( $details, $body_color, $muted );
                $details = array();
                $html .= '<hr style="border:0;border-top:1px solid #e4e7ec;margin:18px 0;" />';
                continue;
            }

            // Move a standalone action heading into the shared button group.
            $line_action = self::action_label_from_text( $line );
            if ( $line_action && ! preg_match( '~https?://~i', $line ) ) {
                $pending_action = $line_action;
                continue;
            }

            if ( preg_match( '/^Salon and appointment links:?$/i', $line ) ) {
                continue;
            }

            if ( preg_match( '~(https?://[^\s<>]+)~i', $line, $match, PREG_OFFSET_CAPTURE ) ) {
                $raw_url = rtrim( $match[1][0], '.,;:!?)\]' );
                $url = esc_url( $raw_url );
                if ( $url ) {
                    $before = trim( substr( $line, 0, $match[1][1] ) );
                    if ( preg_match( '/^website\s*:?$/i', rtrim( $before, ': -' ) ) ) {
                        $salon_links[] = array( 'url' => $url, 'label' => __( 'Visit our website', 'yatoon-booking-system' ) );
                        continue;
                    }
                    $label = $pending_action ? $pending_action : self::button_label( $before, $raw_url );
                    if ( ! $pending_action && ! self::action_label_from_text( $before ) && $before ) {
                        $html .= '<p style="margin:0 0 8px;color:' . $body_color . ';">' . esc_html( rtrim( $before, ': -' ) ) . '</p>';
                    }
                    $actions[] = array( 'url' => $url, 'label' => $label );
                    $pending_action = '';
                    $html .= self::render_detail_table( $details, $body_color, $muted );
                    $details = array();
                    continue;
                }
            }

            // Keep address lines in the email body, but make them open a map.
            if ( preg_match( '/^(?:address|location)\s*:\s*(.+)$/i', $line, $match ) ) {
                $html .= self::render_detail_table( $details, $body_color, $muted );
                $details = array();
                $address = trim( $match[1] );
                $map_url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $address );
                $locations[] = array( 'url' => esc_url( $map_url ), 'label' => $address );
                continue;
            }

            // Convert telephone, email, and unlabeled phone-only lines to native links.
            $phone_match = array();
            $has_phone_label = preg_match( '/^(?:phone|tel|call|📞)\s*:?\s*(.+)$/iu', $line, $phone_match );
            if ( $has_phone_label || preg_match( '/^[+()0-9.\-\s]{7,}$/', $line ) ) {
                $phone = $has_phone_label ? trim( $phone_match[1] ) : $line;
                $phone_href = preg_replace( '/[^0-9+]/', '', $phone );
                if ( strlen( preg_replace( '/\D/', '', $phone_href ) ) >= 7 ) {
                    $html .= self::render_detail_table( $details, $body_color, $muted );
                    $details = array();
                    $html .= '<p style="margin:8px 0;color:' . $body_color . ';">' . ( preg_match( '/^(?:phone|tel|call|📞)/iu', $line ) ? esc_html__( 'Phone:', 'yatoon-booking-system' ) . ' ' : '' ) . '<a href="tel:' . esc_attr( $phone_href ) . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $phone ) . '</a></p>';
                    continue;
                }
            }
            if ( preg_match( '/(?:email|✉️|📧)\s*:?\s*([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/iu', $line, $match ) || preg_match( '/^([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})$/i', $line, $match ) ) {
                $email = $match[1];
                $html .= self::render_detail_table( $details, $body_color, $muted );
                $details = array();
                $html .= '<p style="margin:8px 0;color:' . $body_color . ';">' . ( preg_match( '/^(?:email|✉️|📧)/iu', $line ) ? esc_html__( 'Email:', 'yatoon-booking-system' ) . ' ' : '' ) . '<a href="mailto:' . esc_attr( sanitize_email( $email ) ) . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $email ) . '</a></p>';
                continue;
            }

            // Appointment facts become a compact, aligned details panel.
            if ( preg_match( '/^(Service|Option|Staff|Technician|Date|New Date|Time|New Time|Duration|Price|Total|Notes)\s*:\s*(.*)$/i', $line, $match ) ) {
                $details[] = array( trim( $match[1] ), trim( $match[2] ) );
                continue;
            }

            $html .= self::render_detail_table( $details, $body_color, $muted );
            $details = array();
            $html .= '<p style="margin:0 0 10px;color:' . $body_color . ';">' . esc_html( $line ) . '</p>';
        }

        $html .= self::render_detail_table( $details, $body_color, $muted );
        $html .= self::render_action_panel( $actions, $locations, $salon_links, $accent, $is_confirmation );
        if ( $closing ) {
            $html .= '<div style="border-top:1px solid #e4e7ec;margin:16px 0 0;padding:14px 0 0;">';
            foreach ( $closing as $line ) {
                $html .= '<p style="margin:0 0 6px;color:' . $body_color . ';">' . esc_html( $line ) . '</p>';
            }
            $html .= '</div>';
        }
        return $html;
    }

    /** Keep action links, directions, and salon links in one compact area. */
    private static function render_action_panel( $actions, $locations, $salon_links, $accent, $is_confirmation ) {
        if ( ! $actions && ! $locations && ! $salon_links ) {
            return '';
        }
        $calendar = array();
        $manage = array();
        $other = array();
        foreach ( $actions as $action ) {
            if ( __( 'Add to calendar', 'yatoon-booking-system' ) === $action['label'] ) {
                $calendar[] = $action;
            } elseif ( __( 'Manage appointment', 'yatoon-booking-system' ) === $action['label'] ) {
                $manage[] = $action;
            } else {
                $other[] = $action;
            }
        }
        if ( $is_confirmation ) {
            $ordered_actions = array_merge( $calendar, $other, $manage );
        } else {
            $ordered_actions = array_merge( $calendar, $manage, $other );
        }

        $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:18px 0 4px;border:1px solid #e4e7ec;border-radius:12px;background:#f8fafc;"><tr><td align="center" style="padding:12px 10px;">';
        $button = static function ( $action, $primary ) use ( $accent ) {
            $background = $primary ? esc_attr( $accent ) : '#ffffff';
            $text_color = $primary ? '#ffffff' : esc_attr( $accent );
            return '<p style="margin:5px 0 10px;"><a href="' . $action['url'] . '" style="background:' . $background . ';border:1px solid ' . esc_attr( $accent ) . ';border-radius:8px;color:' . $text_color . ';display:inline-block;font-size:14px;font-weight:700;line-height:1.2;padding:12px 18px;text-align:center;text-decoration:none;">' . esc_html( $action['label'] ) . '</a></p>';
        };

        if ( $is_confirmation ) {
            foreach ( $calendar as $action ) {
                $html .= $button( $action, true );
            }
            foreach ( $locations as $location ) {
                $html .= '<p style="margin:8px 0;color:#344054;font-size:14px;line-height:1.5;"><strong>' . esc_html__( 'Salon address', 'yatoon-booking-system' ) . '</strong><br><a href="' . $location['url'] . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $location['label'] ) . '</a></p>';
            }
            foreach ( $salon_links as $salon_link ) {
                $html .= '<p style="margin:6px 0;color:#344054;font-size:14px;"><a href="' . $salon_link['url'] . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $salon_link['label'] ) . '</a></p>';
            }
            foreach ( $manage as $action ) {
                $html .= $button( $action, false );
            }
            foreach ( $other as $action ) {
                $html .= $button( $action, false );
            }
        } else {
            foreach ( $ordered_actions as $index => $action ) {
                $html .= $button( $action, 0 === $index );
            }
            foreach ( $locations as $location ) {
                $html .= '<p style="margin:8px 0;color:#344054;font-size:14px;"><strong>' . esc_html__( 'Salon address', 'yatoon-booking-system' ) . '</strong><br><a href="' . $location['url'] . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $location['label'] ) . '</a></p>';
            }
            foreach ( $salon_links as $salon_link ) {
                $html .= '<p style="margin:6px 0;color:#344054;font-size:14px;"><a href="' . $salon_link['url'] . '" style="color:' . esc_attr( $accent ) . ';text-decoration:underline;">' . esc_html( $salon_link['label'] ) . '</a></p>';
            }
        }
        return $html . '</td></tr></table>';
    }

    private static function render_detail_table( $details, $body_color, $muted ) {
        if ( empty( $details ) ) {
            return '';
        }
        $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:12px 0 18px;border:1px solid #e4e7ec;border-radius:10px;background:#f8fafc;">';
        foreach ( $details as $row ) {
            $html .= '<tr><td style="padding:7px 12px;color:#667085;font-size:13px;vertical-align:top;width:32%;">' . esc_html( $row[0] ) . '</td><td style="padding:7px 12px;color:#344054;font-size:14px;font-weight:600;vertical-align:top;">' . esc_html( $row[1] ) . '</td></tr>';
        }
        return $html . '</table>';
    }

    private static function button_label( $before, $url ) {
        $text = strtolower( trim( rtrim( $before, " \t\n\r\0\x0B:.-" ) ) );
        if ( preg_match( '/^(?:add to (?:your )?calendar|add (?:this )?appointment to (?:your )?calendar)$/', $text ) || false !== strpos( strtolower( $url ), '.ics' ) ) {
            return __( 'Add to calendar', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:share (?:your )?feedback(?: on google)?|google review|leave (?:us )?(?:a )?google review)$/', $text ) ) {
            return __( 'Share your feedback on Google', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:book another appointment|book an appointment|book now|book again|make another appointment)$/', $text ) ) {
            return false !== strpos( $text, 'another' ) ? __( 'Book another appointment', 'yatoon-booking-system' ) : __( 'Book an appointment', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:manage (?:your )?appointment|(?:reschedule or cancel|cancel or reschedule)(?: here| online)?|manage, reschedule,? or cancel)$/', $text ) ) {
            return __( 'Manage appointment', 'yatoon-booking-system' );
        }
        $special = self::special_action_label( $text );
        if ( $special ) {
            return $special;
        }
        // Saved reminder templates may contain only {manage_link}, without a
        // heading. Recognize the query key used by get_manage_url(), including
        // its home-page fallback, without changing the destination or token.
        $query = wp_parse_url( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ), PHP_URL_QUERY );
        $args = array();
        if ( is_string( $query ) ) {
            parse_str( $query, $args );
        }
        if ( isset( $args['yatoon_token'] ) && is_string( $args['yatoon_token'] ) && '' !== trim( $args['yatoon_token'] ) ) {
            return __( 'Manage appointment', 'yatoon-booking-system' );
        }
        return __( 'Open link', 'yatoon-booking-system' );
    }

    private static function action_label_from_text( $prefix ) {
        $text = strtolower( trim( rtrim( $prefix, " \t\n\r\0\x0B:.-" ) ) );
        if ( preg_match( '/^(?:add to (?:your )?calendar|add (?:this )?appointment to (?:your )?calendar)$/', $text ) ) {
            return __( 'Add to calendar', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:share (?:your )?feedback(?: on google)?|google review|leave (?:us )?(?:a )?google review)$/', $text ) ) {
            return __( 'Share your feedback on Google', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:book another appointment|book an appointment|book now|book again|make another appointment)$/', $text ) ) {
            return false !== strpos( $text, 'another' ) ? __( 'Book another appointment', 'yatoon-booking-system' ) : __( 'Book an appointment', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:manage (?:your )?appointment|(?:reschedule or cancel|cancel or reschedule)(?: here| online)?|manage, reschedule,? or cancel|self-service link)$/', $text ) ) {
            return __( 'Manage appointment', 'yatoon-booking-system' );
        }
        return self::special_action_label( $text );
    }

    /** 4.9.0 buttons: pre-visit form and book-again links. */
    private static function special_action_label( $text ) {
        if ( preg_match( '/^(?:complete (?:your )?pre-visit form|pre-visit form|before your visit)$/', $text ) ) {
            return __( 'Complete pre-visit form', 'yatoon-booking-system' );
        }
        if ( preg_match( '/^(?:book (?:your )?next visit|book this again|rebook)$/', $text ) ) {
            return __( 'Book your next visit', 'yatoon-booking-system' );
        }
        return '';
    }
}
